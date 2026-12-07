<?php

declare(strict_types=1);

namespace PsvCal\Controller;

use Doctrine\DBAL\Connection;
use PsvCal\Database;
use PsvCal\Http\Request;
use PsvCal\Http\Response;
use PsvCal\Service\UpstreamSyncService;
use PsvCal\Support\Crypto;

/**
 * Phone/Desktop management WebUI (Bootstrap 5 CSS & JS) for configuring CalDAV/ICS upstreams
 * and confirming PS Vita QR pairing.
 */
final class WebUiController
{
    /**
     * All 24 official Google Calendar calendar colors (colorId => #rrggbb). PS Vita renders
     * <ical:calendar-color> directly, so custom #RRGGBB values are accepted as well.
     *
     * @var array<string, string>
     */
    private const COLOR_PRESETS = [
        '1' => '#ac725e', '2' => '#d06b64', '3' => '#f83a22', '4' => '#fa573c',
        '5' => '#ff7537', '6' => '#ffad46', '7' => '#42d692', '8' => '#16a765',
        '9' => '#7bd148', '10' => '#b3dc6c', '11' => '#fbe983', '12' => '#fad165',
        '13' => '#92e1c0', '14' => '#9fe1e7', '15' => '#9fc6e7', '16' => '#4986e7',
        '17' => '#9a9cff', '18' => '#b99aff', '19' => '#c2c2c2', '20' => '#cabdbf',
        '21' => '#cca6ac', '22' => '#f691b2', '23' => '#cd74e6', '24' => '#a47ae2',
    ];

    /** @var array<string, string> */
    private const COLOR_LABELS = [
        '1' => '可可棕', '2' => '火烈鸟', '3' => '番茄红', '4' => '橘红',
        '5' => '南瓜橙', '6' => '橘黄', '7' => '薄荷绿', '8' => '翡翠绿',
        '9' => '青柠绿', '10' => '牛油果', '11' => '香蕉黄', '12' => '向日葵',
        '13' => '鼠尾草', '14' => '孔雀青', '15' => '天空蓝', '16' => '蓝莓',
        '17' => '薰衣草', '18' => '紫藤', '19' => '石墨灰', '20' => '雾灰',
        '21' => '玫瑰灰', '22' => '樱花粉', '23' => '兰花紫', '24' => '葡萄紫',
    ];

    /** Distinct default color order used when auto-assigning colors to discovered calendars. */
    private const AUTO_COLOR_ORDER = ['16', '7', '3', '6', '23', '13', '22', '9', '24', '5', '15', '1'];

    private const DASHBOARD_JS = <<<'JS'
(function () {
  var PALETTE = window.PSVCAL_PALETTE || [];
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function normHex(h) {
    h = String(h || '').trim();
    var m = /^#?([0-9a-f]{6})([0-9a-f]{2})?$/i.exec(h);
    if (m) return '#' + m[1].toLowerCase();
    m = /^#?([0-9a-f])([0-9a-f])([0-9a-f])$/i.exec(h);
    if (m) return ('#' + m[1] + m[1] + m[2] + m[2] + m[3] + m[3]).toLowerCase();
    return null;
  }
  function presetByHex(hex) {
    for (var i = 0; i < PALETTE.length; i++) { if (PALETTE[i].hex === hex) return PALETTE[i]; }
    return null;
  }
  function labelFor(hex) { var p = presetByHex(hex); return p ? (p.label + ' ' + hex) : ('自定义 ' + hex); }

  // Builds a visual swatch grid + custom color input. onChange(hex) is invoked on every change.
  function buildPicker(container, initialHex, onChange) {
    var current = normHex(initialHex) || '#4986e7';
    var grid = document.createElement('div');
    grid.className = 'swatch-grid mb-2';
    PALETTE.forEach(function (p) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'swatch';
      b.title = p.label + ' ' + p.hex;
      b.style.background = p.hex;
      b.setAttribute('data-hex', p.hex);
      b.addEventListener('click', function () { set(p.hex); });
      grid.appendChild(b);
    });
    var customRow = document.createElement('div');
    customRow.className = 'd-flex align-items-center gap-2 small text-body-secondary';
    customRow.innerHTML = '<input type="color" class="form-control form-control-color"><span>自定义颜色</span><input type="text" class="form-control form-control-sm font-monospace" style="max-width:110px" maxlength="7" placeholder="#RRGGBB">';
    var colorInput = customRow.querySelector('input[type=color]');
    var textInput = customRow.querySelector('input[type=text]');
    colorInput.addEventListener('input', function () { set(colorInput.value); });
    textInput.addEventListener('change', function () { var h = normHex(textInput.value); if (h) set(h); else textInput.value = current; });
    container.innerHTML = '';
    container.appendChild(grid);
    container.appendChild(customRow);
    function set(hex) {
      hex = normHex(hex);
      if (!hex) return;
      current = hex;
      colorInput.value = hex;
      textInput.value = hex;
      Array.prototype.forEach.call(grid.children, function (el) {
        el.classList.toggle('active', el.getAttribute('data-hex') === hex);
      });
      onChange(hex);
    }
    set(current);
    return { get: function () { return current; }, set: set };
  }

  document.addEventListener('DOMContentLoaded', function () {
    var form = $('upstream-form');
    if (!form) return;
    var typeSel = $('up-type');
    var nameInput = $('up-name');

    function applyMainColor(hex) {
      var p = presetByHex(hex);
      $('main-color-id').value = p ? p.id : '';
      $('main-color-hex').value = hex;
      $('main-color-dot').style.background = hex;
      $('main-color-label').textContent = labelFor(hex);
      $('main-color-preview').style.borderLeftColor = hex;
    }
    var mainPicker = buildPicker($('main-color-picker'), '#4986e7', applyMainColor);
    nameInput.addEventListener('input', function () { $('main-preview-name').textContent = nameInput.value || '示例日程'; });

    function toggleType() {
      var isCalDav = typeSel.value === 'caldav';
      $('caldav-only-fields').style.display = isCalDav ? 'block' : 'none';
      $('name-optional-hint').style.display = isCalDav ? 'inline' : 'none';
      nameInput.required = !isCalDav;
      $('url-hint').textContent = isCalDav
        ? 'CalDAV 可填写服务根地址（如 Nextcloud 的 /remote.php/dav），将自动发现账号下的全部日历。'
        : '支持 https://、http:// 或 webcal:// 链接。';
      $('up-url').placeholder = isCalDav ? 'https://example.com/remote.php/dav' : 'https://example.com/calendar.ics';
      $('submit-label').textContent = isCalDav ? '验证并发现日历' : '保存上游日历';
      $('discover-error').classList.add('d-none');
    }
    typeSel.addEventListener('change', toggleType);
    toggleType();

    function busy(spinnerId, btn, on) { $(spinnerId).classList.toggle('d-none', !on); btn.disabled = on; }
    function showErr(id, msg) { var el = $(id); el.textContent = msg; el.classList.toggle('d-none', !msg); }

    var discovered = [];
    var rowPickers = [];
    var lastCreds = null;

    form.addEventListener('submit', function (ev) {
      if (typeSel.value !== 'caldav') return; // ICS: normal form submit
      ev.preventDefault();
      showErr('discover-error', '');
      var btn = $('upstream-submit');
      busy('submit-spinner', btn, true);
      var body = new URLSearchParams();
      body.set('csrf', $('csrf-token').value);
      body.set('url', $('up-url').value.trim());
      body.set('username', $('up-user').value.trim());
      body.set('password', $('up-pass').value);
      lastCreds = { url: body.get('url'), username: body.get('username'), password: body.get('password') };
      fetch('/upstreams/discover', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false, error: '服务器返回了无法解析的响应（HTTP ' + r.status + '）。' }; }); })
        .then(function (data) {
          busy('submit-spinner', btn, false);
          if (!data.ok) { showErr('discover-error', data.error || '验证失败。'); return; }
          openModal(data.collections || []);
        })
        .catch(function (e) { busy('submit-spinner', btn, false); showErr('discover-error', '请求失败：' + e); });
    });

    function openModal(collections) {
      discovered = collections;
      rowPickers = [];
      var list = $('discover-list');
      list.innerHTML = '';
      showErr('batch-error', '');
      var newCount = collections.filter(function (c) { return !c.already_added; }).length;
      $('discover-summary').textContent = '认证成功，发现 ' + collections.length + ' 个日历' + (newCount < collections.length ? '（其中 ' + (collections.length - newCount) + ' 个已添加）' : '') + '。勾选需要同步到 PS Vita 的日历，并为每个日历设置名称与颜色。';
      var defaultChosen = false;
      var typedName = nameInput.value.trim();
      collections.forEach(function (c, i) {
        var checked = !c.already_added && !c.is_birthday;
        var isDefault = checked && !defaultChosen && !c.is_birthday;
        if (isDefault) defaultChosen = true;
        var initialHex = (i === 0 && collections.length === 1) ? mainPicker.get() : (c.suggested_color || '#4986e7');
        var initialName = (collections.length === 1 && typedName) ? typedName : c.display_name;
        var item = document.createElement('div');
        item.className = 'list-group-item';
        item.innerHTML =
          '<div class="d-flex align-items-start gap-3">' +
          '<input class="form-check-input mt-2 flex-shrink-0 js-check" type="checkbox"' + (checked ? ' checked' : '') + (c.already_added ? ' disabled' : '') + '>' +
          '<div class="flex-grow-1">' +
          '<div class="d-flex flex-wrap align-items-center gap-2 mb-2">' +
          '<span class="color-pill"><span class="dot js-dot"></span><span class="js-label"></span></span>' +
          (c.is_birthday ? '<span class="badge text-bg-warning">生日日历 · 只读</span>' : '') +
          (c.already_added ? '<span class="badge text-bg-secondary">已添加</span>' : '') +
          '<label class="ms-auto small form-check-label"><input class="form-check-input js-default" type="radio" name="discover-default"' + (isDefault ? ' checked' : '') + (c.already_added ? ' disabled' : '') + '> 默认写入</label>' +
          '</div>' +
          '<input class="form-control form-control-sm mb-1 js-name" type="text" value="' + esc(initialName) + '"' + (c.already_added ? ' disabled' : '') + '>' +
          '<div class="small text-body-secondary text-break mb-2">' + esc(c.url) + '</div>' +
          '<div class="cal-preview mb-2 js-preview">' + esc(initialName) + '</div>' +
          '<button type="button" class="btn btn-sm btn-outline-secondary js-toggle-picker"' + (c.already_added ? ' disabled' : '') + '>更改颜色</button>' +
          '<div class="js-picker mt-2 d-none"></div>' +
          '</div></div>';
        list.appendChild(item);
        var dot = item.querySelector('.js-dot');
        var label = item.querySelector('.js-label');
        var preview = item.querySelector('.js-preview');
        var nameEl = item.querySelector('.js-name');
        var pickerBox = item.querySelector('.js-picker');
        nameEl.addEventListener('input', function () { preview.textContent = nameEl.value || c.display_name; });
        item.querySelector('.js-toggle-picker').addEventListener('click', function () { pickerBox.classList.toggle('d-none'); });
        var picker = buildPicker(pickerBox, initialHex, function (hex) {
          dot.style.background = hex;
          label.textContent = labelFor(hex);
          preview.style.borderLeftColor = hex;
        });
        rowPickers.push({ el: item, picker: picker, data: c });
      });
      bootstrap.Modal.getOrCreateInstance($('caldavDiscoverModal')).show();
    }

    $('batch-submit').addEventListener('click', function () {
      showErr('batch-error', '');
      var items = [];
      rowPickers.forEach(function (rp) {
        var chk = rp.el.querySelector('.js-check');
        if (!chk.checked || chk.disabled) return;
        items.push({
          url: rp.data.url,
          name: rp.el.querySelector('.js-name').value.trim() || rp.data.display_name,
          background_color: rp.picker.get(),
          is_default: rp.el.querySelector('.js-default').checked ? 1 : 0,
          is_birthday: rp.data.is_birthday ? 1 : 0
        });
      });
      if (items.length === 0) { showErr('batch-error', '请至少勾选一个日历。'); return; }
      var btn = $('batch-submit');
      busy('batch-spinner', btn, true);
      var body = new URLSearchParams();
      body.set('csrf', $('csrf-token').value);
      body.set('username', lastCreds ? lastCreds.username : '');
      body.set('password', lastCreds ? lastCreds.password : '');
      body.set('items', JSON.stringify(items));
      fetch('/upstreams/batch', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false, error: '服务器返回了无法解析的响应（HTTP ' + r.status + '）。' }; }); })
        .then(function (data) {
          busy('batch-spinner', btn, false);
          if (!data.ok) { showErr('batch-error', data.error || '导入失败。'); return; }
          window.location.href = '/';
        })
        .catch(function (e) { busy('batch-spinner', btn, false); showErr('batch-error', '请求失败：' + e); });
    });

    // --- Edit existing upstream modal ---
    var editModalEl = $('editUpstreamModal');
    var editForm = $('edit-upstream-form');
    var editNameInput = $('edit-up-name');
    if (editModalEl && editForm && editNameInput) {
      var editPicker = buildPicker($('edit-color-picker'), '#4986e7', function (hex) {
        var p = presetByHex(hex);
        $('edit-color-id').value = p ? p.id : '';
        $('edit-color-hex').value = hex;
        $('edit-color-dot').style.background = hex;
        $('edit-color-label').textContent = labelFor(hex);
        $('edit-color-preview').style.borderLeftColor = hex;
      });
      editNameInput.addEventListener('input', function () {
        $('edit-preview-name').textContent = editNameInput.value || '示例日程';
      });
      Array.prototype.forEach.call(document.querySelectorAll('.js-edit-upstream'), function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-id') || '';
          var name = btn.getAttribute('data-name') || '';
          var color = normHex(btn.getAttribute('data-color') || '') || '#4986e7';
          editForm.action = '/upstreams/' + encodeURIComponent(id) + '/update';
          editNameInput.value = name;
          $('edit-preview-name').textContent = name || '示例日程';
          editPicker.set(color);
          bootstrap.Modal.getOrCreateInstance(editModalEl).show();
        });
      });
    }
  });
})();
JS;

    public function __construct(
        private Connection $db,
        private Crypto $crypto,
        private UpstreamSyncService $syncService
    ) {
    }

    public function dashboard(Request $request): Response
    {
        $user = $this->currentUser();
        $flashHtml = $this->consumeFlashHtml();

        if ($user === null) {
            $body = $flashHtml
                . '<div class="row justify-content-center"><div class="col-md-8 col-lg-6">'
                . '<div class="card shadow-sm"><div class="card-body p-4 text-center">'
                . '<h1 class="h3 mb-3">PSVCal 控制台</h1>'
                . '<p class="text-body-secondary mb-4">为 PS Vita 原生日历提供 CalDAV（读缓存 + 写透传）与外部 ICS / Webcal（只读定时订阅）协议桥接。</p>'
                . '<a class="btn btn-primary btn-lg" href="/auth/github">使用 GitHub 登录 / Sign in with GitHub</a>'
                . '</div></div></div></div>';

            return Response::html($this->renderLayout('PSVCal', $body, null));
        }

        $userId = (int) $user['id'];
        $upstreams = $this->fetchUpstreams($userId);
        $tokens = $this->fetchActiveTokens($userId);
        $csrf = $this->csrfToken();

        $allUpstreamIds = [];
        foreach ($upstreams as $up) {
            $allUpstreamIds[] = (int) $up['id'];
        }
        $syncMetaMap = $this->syncService->getSyncStateMap($allUpstreamIds);

        $rowsHtml = '';
        if ($upstreams === []) {
            $rowsHtml = '<div class="text-body-secondary py-2">尚未配置任何上游日历。添加 CalDAV 或 ICS 订阅后，在 PS Vita 上刷新同步即可自动生效。</div>';
        } else {
            $rowsHtml = '<div class="list-group list-group-flush">';
            foreach ($upstreams as $up) {
                $id = (int) $up['id'];
                $isCalDav = $up['type'] === 'caldav';
                $isDefault = (int) $up['is_default'] === 1;

                $badge = $isCalDav
                    ? ($isDefault
                        ? '<span class="badge text-bg-primary">CalDAV · 默认写入</span>'
                        : '<span class="badge text-bg-secondary">CalDAV · 可读写</span>')
                    : '<span class="badge text-bg-info">ICS · 只读订阅</span>';

                $meta = $syncMetaMap[$id] ?? null;
                if ($meta === null) {
                    $syncInfoHtml = '<div class="small text-body-secondary mt-1">缓存状态：<span class="badge text-bg-light border">等待首次同步</span></div>';
                } else {
                    $st = (string) ($meta['last_status'] ?? 'pending');
                    $cnt = (int) ($meta['event_count'] ?? 0);
                    $fetched = (string) ($meta['last_fetched_at'] ?? '');
                    if ($st === 'error') {
                        $syncInfoHtml = '<div class="small text-danger mt-1">上次同步失败（保留旧缓存 ' . $cnt . ' 条）：'
                            . $this->e((string) ($meta['last_error'] ?? '')) . '</div>';
                    } else {
                        $syncInfoHtml = '<div class="small text-success mt-1">已缓存 ' . $cnt . ' 条事件'
                            . ($fetched !== '' ? ' · 更新于 ' . $this->e($fetched) : '') . '</div>';
                    }
                }

                $extraActionBtn = '';
                if ($isCalDav && !$isDefault) {
                    $extraActionBtn .= '<form method="POST" action="/upstreams/' . $id . '/default" class="d-inline">'
                        . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
                        . '<button class="btn btn-outline-primary btn-sm" type="submit">设为默认写入</button></form> ';
                }
                $extraActionBtn .= '<form method="POST" action="/upstreams/' . $id . '/sync" class="d-inline">'
                    . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
                    . '<button class="btn btn-outline-secondary btn-sm" type="submit">立即同步</button></form> ';

                $rowsHtml .= '<div class="list-group-item px-0">'
                    . '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">'
                    . '<div>'
                    . '<div class="d-flex align-items-center gap-2">'
                    . '<span class="rounded-circle d-inline-block" title="' . $this->e((string) $up['background_color']) . '" style="width:14px;height:14px;box-shadow:inset 0 0 0 1px rgba(0,0,0,.15);background:' . $this->e((string) $up['background_color']) . '"></span>'
                    . '<strong>' . $this->e((string) $up['name']) . '</strong> ' . $badge
                    . ' <span class="small text-body-secondary font-monospace">' . $this->e((string) $up['background_color']) . '</span>'
                    . '</div>'
                    . '<div class="small text-body-secondary text-break mt-1">' . $this->e((string) $up['url']) . '</div>'
                    . $syncInfoHtml
                    . '</div>'
                    . '<div class="d-flex flex-wrap gap-1">'
                    . $extraActionBtn
                    . '<button type="button" class="btn btn-outline-dark btn-sm js-edit-upstream"'
                    . ' data-id="' . $id . '"'
                    . ' data-name="' . $this->e((string) $up['name']) . '"'
                    . ' data-color="' . $this->e((string) $up['background_color']) . '">编辑</button>'
                    . '<form method="POST" action="/upstreams/' . $id . '/delete" class="d-inline" onsubmit="return confirm(\'确定删除此上游日历？\');">'
                    . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
                    . '<button class="btn btn-outline-danger btn-sm" type="submit">删除</button></form>'
                    . '</div>'
                    . '</div>'
                    . '</div>';
            }
            $rowsHtml .= '</div>';
        }

        $tokensHtml = '';
        if ($tokens === []) {
            $tokensHtml = '<div class="text-body-secondary">暂无已配对的 PS Vita 设备。在 PSV 日历登录 Google 后扫描二维码即可完成配对。</div>';
        } else {
            $tokensHtml = '<div class="list-group list-group-flush">';
            foreach ($tokens as $tok) {
                $tid = (int) $tok['id'];
                $tokensHtml .= '<div class="list-group-item px-0 d-flex justify-content-between align-items-center">'
                    . '<div><strong>PS Vita #' . $tid . '</strong>'
                    . '<div class="small text-body-secondary">配对于 ' . $this->e((string) $tok['created_at']) . '</div></div>'
                    . '<form method="POST" action="/tokens/' . $tid . '/revoke" class="d-inline">'
                    . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
                    . '<button class="btn btn-outline-danger btn-sm" type="submit">吊销设备</button></form>'
                    . '</div>';
            }
            $tokensHtml .= '</div>';
        }

        $paletteJson = $this->paletteJson();

        $body = $flashHtml
            . '<style>'
            . '.swatch-grid{display:grid;grid-template-columns:repeat(8,1fr);gap:6px;}'
            . '.swatch{width:100%;aspect-ratio:1/1;border-radius:50%;border:2px solid #fff;box-shadow:0 0 0 1px rgba(0,0,0,.15);cursor:pointer;padding:0;}'
            . '.swatch.active{box-shadow:0 0 0 2px #000;}'
            . '.color-pill{display:inline-flex;align-items:center;gap:8px;padding:4px 12px 4px 4px;border-radius:999px;background:#f1f3f5;font-size:.875rem;}'
            . '.color-pill .dot{width:22px;height:22px;border-radius:50%;box-shadow:inset 0 0 0 1px rgba(0,0,0,.15);}'
            . '.cal-preview{border-left:6px solid #4986e7;border-radius:4px;background:#fff;padding:6px 10px;font-size:.875rem;box-shadow:0 1px 2px rgba(0,0,0,.08);}'
            . 'input[type=color].form-control-color{width:42px;height:34px;padding:2px;}'
            . '</style>'
            . '<div class="row g-4">'
            . '<div class="col-lg-7">'
            . '<div class="card shadow-sm mb-4">'
            . '<div class="card-header bg-white fw-semibold">我的日历上游</div>'
            . '<div class="card-body">' . $rowsHtml . '</div>'
            . '</div>'
            . '<div class="card shadow-sm">'
            . '<div class="card-header bg-white fw-semibold">已配对的 PS Vita 设备</div>'
            . '<div class="card-body">' . $tokensHtml . '</div>'
            . '</div>'
            . '</div>'
            . '<div class="col-lg-5">'
            . '<div class="card shadow-sm">'
            . '<div class="card-header bg-white fw-semibold">添加新上游日历</div>'
            . '<div class="card-body">'
            . '<form method="POST" action="/upstreams" id="upstream-form">'
            . '<input type="hidden" name="csrf" id="csrf-token" value="' . $this->e($csrf) . '">'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-type">上游类型</label>'
            . '<select class="form-select" id="up-type" name="type">'
            . '<option value="caldav">CalDAV（读写）</option>'
            . '<option value="ics">ICS / Webcal（只读定时订阅）</option>'
            . '</select>'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-name">日历名称 <span class="text-body-secondary small" id="name-optional-hint">（CalDAV 可留空，自动使用服务器上的日历名）</span></label>'
            . '<input class="form-control" id="up-name" type="text" name="name" placeholder="例如：个人日历 / 节假日订阅">'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-url">日历地址 (URL)</label>'
            . '<input class="form-control" id="up-url" type="url" name="url" required placeholder="https://example.com/remote.php/dav">'
            . '<div class="form-text" id="url-hint">CalDAV 可填写服务根地址（如 Nextcloud 的 /remote.php/dav），将自动发现账号下的全部日历。</div>'
            . '</div>'
            . '<div id="caldav-only-fields">'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-user">CalDAV 用户名</label>'
            . '<input class="form-control" id="up-user" type="text" name="username" autocomplete="username" placeholder="可选">'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-pass">CalDAV 密码 / 应用专用密码</label>'
            . '<input class="form-control" id="up-pass" type="password" name="password" autocomplete="current-password" placeholder="经 AES-256-GCM 加密存储">'
            . '</div>'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label d-flex justify-content-between align-items-center">显示颜色'
            . '<span class="color-pill"><span class="dot" id="main-color-dot"></span><span id="main-color-label"></span></span></label>'
            . '<input type="hidden" name="color_id" id="main-color-id" value="16">'
            . '<input type="hidden" name="background_color" id="main-color-hex" value="#4986e7">'
            . '<div id="main-color-picker"></div>'
            . '<div class="cal-preview mt-2" id="main-color-preview">PS Vita 日历预览 · <span id="main-preview-name">示例日程</span></div>'
            . '</div>'
            . '<div class="alert alert-danger d-none small" id="discover-error"></div>'
            . '<button class="btn btn-dark w-100" type="submit" id="upstream-submit">'
            . '<span class="spinner-border spinner-border-sm me-1 d-none" id="submit-spinner"></span>'
            . '<span id="submit-label">验证并发现日历</span></button>'
            . '</form>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            // --- CalDAV discovery modal ---
            . '<div class="modal fade" id="caldavDiscoverModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">'
            . '<div class="modal-header"><h5 class="modal-title">选择要同步的 CalDAV 日历</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            . '<div class="modal-body">'
            . '<div class="alert alert-success small py-2" id="discover-summary"></div>'
            . '<div id="discover-list" class="list-group"></div>'
            . '<div class="alert alert-danger d-none small mt-3" id="batch-error"></div>'
            . '</div>'
            . '<div class="modal-footer">'
            . '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">取消</button>'
            . '<button type="button" class="btn btn-dark" id="batch-submit">'
            . '<span class="spinner-border spinner-border-sm me-1 d-none" id="batch-spinner"></span>导入已勾选日历</button>'
            . '</div>'
            . '</div></div></div>'
            // --- Edit existing upstream modal ---
            . '<div class="modal fade" id="editUpstreamModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog"><div class="modal-content">'
            . '<form method="POST" action="" id="edit-upstream-form">'
            . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
            . '<div class="modal-header"><h5 class="modal-title">编辑上游日历</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            . '<div class="modal-body">'
            . '<div class="mb-3">'
            . '<label class="form-label" for="edit-up-name">日历名称</label>'
            . '<input class="form-control" id="edit-up-name" type="text" name="name" required maxlength="120" placeholder="请输入日历名称">'
            . '</div>'
            . '<div class="mb-2">'
            . '<label class="form-label d-flex justify-content-between align-items-center">显示颜色'
            . '<span class="color-pill"><span class="dot" id="edit-color-dot"></span><span id="edit-color-label"></span></span></label>'
            . '<input type="hidden" name="color_id" id="edit-color-id" value="16">'
            . '<input type="hidden" name="background_color" id="edit-color-hex" value="#4986e7">'
            . '<div id="edit-color-picker"></div>'
            . '<div class="cal-preview mt-2" id="edit-color-preview">PS Vita 日历预览 · <span id="edit-preview-name">示例日程</span></div>'
            . '</div>'
            . '</div>'
            . '<div class="modal-footer">'
            . '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">取消</button>'
            . '<button type="submit" class="btn btn-dark">保存修改</button>'
            . '</div>'
            . '</form>'
            . '</div></div></div>'
            . '<script>window.PSVCAL_PALETTE = ' . $paletteJson . ';</script>'
            . '<script>' . self::DASHBOARD_JS . '</script>';

        return Response::html($this->renderLayout('PSVCal 控制台', $body, $user));
    }

    /**
     * Phone-side QR confirmation page. Marks pending session as "scanned" immediately on open.
     *
     * @param array<string, string> $params
     */
    public function pairView(Request $request, array $params): Response
    {
        $token = trim($params['token'] ?? '');
        $session = $this->findPairingSession($token);
        if ($session === null) {
            return Response::html($this->renderLayout(
                '配对失败',
                '<div class="alert alert-danger">配对码不存在或已失效，请在 PS Vita 上重新打开登录页面。</div>',
                $this->currentUser()
            ), 404);
        }

        if ($this->isExpired((string) $session['expires_at']) || $session['status'] === 'expired') {
            $this->markPairingExpired((int) $session['id']);
            return Response::html($this->renderLayout(
                '配对已过期',
                '<div class="alert alert-warning">该二维码已超时失效，请在 PS Vita 上刷新生成新的二维码。</div>',
                $this->currentUser()
            ), 410);
        }

        // Immediately transition pending -> scanned so PS Vita UI updates to "已扫码"
        if ($session['status'] === 'pending') {
            $this->db->update('pairing_sessions', [
                'status' => 'scanned',
                'updated_at' => Database::nowUtc(),
            ], [
                'id' => (int) $session['id'],
                'status' => 'pending',
            ]);
            $session['status'] = 'scanned';
        }

        $user = $this->currentUser();
        if ($user === null) {
            $loginUrl = '/auth/github?next=' . rawurlencode('/pair/' . $token);
            return Response::redirect($loginUrl);
        }

        if ($session['status'] === 'approved' || $session['status'] === 'consumed') {
            return Response::html($this->renderLayout(
                '已完成授权',
                '<div class="card shadow-sm"><div class="card-body text-center p-4">'
                . '<span class="badge text-bg-success fs-6 mb-3">已授权</span>'
                . '<h1 class="h4">此配对码已完成授权</h1>'
                . '<p class="text-body-secondary">请返回 PS Vita 屏幕查看同步状态。</p>'
                . '<a class="btn btn-primary" href="/">前往控制台</a>'
                . '</div></div>',
                $user
            ));
        }

        $csrf = $this->csrfToken();
        $body = '<div class="row justify-content-center"><div class="col-md-8 col-lg-6">'
            . '<div class="card shadow-sm">'
            . '<div class="card-header bg-white fw-semibold">确认配对 PS Vita</div>'
            . '<div class="card-body p-4 text-center">'
            . '<span class="badge text-bg-warning mb-3">已扫码 · 等待确认</span>'
            . '<p class="mb-2">当前登录账号：<strong>' . $this->e((string) $user['github_login']) . '</strong></p>'
            . '<p class="text-body-secondary small mb-1">请核对 PS Vita 屏幕上的确认码</p>'
            . '<div class="display-6 font-monospace fw-bold text-primary mb-3">' . $this->e((string) $session['user_code']) . '</div>'
            . '<p class="text-body-secondary small mb-4">确认后，PS Vita 授权页将自动切换为「已授权」并完成回调。</p>'
            . '<form method="POST" action="/pair/' . $this->e(rawurlencode($token)) . '/confirm">'
            . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
            . '<button class="btn btn-primary btn-lg w-100" type="submit">确认授权并绑定 PS Vita</button>'
            . '</form>'
            . '</div></div></div></div>';

        return Response::html($this->renderLayout('确认配对 PS Vita', $body, $user));
    }

    /**
     * @param array<string, string> $params
     */
    public function pairConfirm(Request $request, array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::redirect('/');
        }
        if (!$this->verifyCsrf($request->post('csrf'))) {
            return Response::html('Invalid CSRF token', 403);
        }

        $token = trim($params['token'] ?? '');
        $session = $this->findPairingSession($token);
        if (
            $session === null
            || !in_array($session['status'], ['pending', 'scanned'], true)
            || $this->isExpired((string) $session['expires_at'])
        ) {
            return Response::html($this->renderLayout(
                '配对不可用',
                '<div class="alert alert-danger">配对码已失效或已被使用。<a href="/" class="alert-link">返回控制台</a></div>',
                $user
            ), 400);
        }

        $authCode = '4/psvcal_' . bin2hex(random_bytes(24));
        $now = Database::nowUtc();
        $codeExpiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + 300);
        $currentExpTs = strtotime((string) ($session['expires_at'] ?? ''));
        $newExpiresAt = ($currentExpTs !== false && $currentExpTs > time() + 300)
            ? (string) $session['expires_at']
            : $codeExpiresAt;

        $this->db->update('pairing_sessions', [
            'status' => 'approved',
            'user_id' => (int) $user['id'],
            'auth_code' => $authCode,
            'expires_at' => $newExpiresAt,
            'updated_at' => $now,
        ], [
            'id' => (int) $session['id'],
        ]);

        return Response::html($this->renderLayout(
            '配对已确认',
            '<div class="row justify-content-center"><div class="col-md-8 col-lg-6">'
            . '<div class="card shadow-sm"><div class="card-body p-4 text-center">'
            . '<span class="badge text-bg-success fs-6 mb-3">已授权</span>'
            . '<h1 class="h4 mb-2">配对成功！</h1>'
            . '<p class="text-body-secondary mb-4">请回到 PS Vita 屏幕，页面将在数秒内自动完成授权并跳转。</p>'
            . '<a class="btn btn-primary" href="/">前往上游管理控制台</a>'
            . '</div></div></div></div>',
            $user
        ));
    }

    public function createUpstream(Request $request): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::redirect('/');
        }
        if (!$this->verifyCsrf($request->post('csrf'))) {
            return Response::html('Invalid CSRF token', 403);
        }

        $userId = (int) $user['id'];
        $type = $request->post('type') === 'caldav' ? 'caldav' : 'ics';
        $name = trim($request->post('name'));
        $url = trim($request->post('url'));
        $username = trim($request->post('username'));
        $password = $request->post('password');
        [$colorId, $bgColor] = $this->resolveColor($request->post('color_id', '16'), $request->post('background_color'));
        $isDefault = ($type === 'caldav' && $request->post('is_default') === '1') ? 1 : 0;

        if ($name === '' || $url === '') {
            $this->flash('danger', '日历名称与 URL 不能为空。');
            return Response::redirect('/');
        }

        $passwordEnc = null;
        if ($type === 'caldav' && $password !== '') {
            $passwordEnc = $this->crypto->encrypt($password);
        }

        $now = Database::nowUtc();
        $newId = $this->db->transactional(
            function (Connection $db) use ($userId, $type, $name, $url, $username, $passwordEnc, $colorId, $bgColor, $isDefault, $now): int {
                if ($isDefault === 1) {
                    $db->update('upstreams', ['is_default' => 0], ['user_id' => $userId]);
                }

                $db->insert('upstreams', [
                    'user_id' => $userId,
                    'type' => $type,
                    'name' => $name,
                    'url' => $url,
                    'username' => $type === 'caldav' && $username !== '' ? $username : null,
                    'password_enc' => $passwordEnc,
                    'color_id' => $colorId,
                    'background_color' => $bgColor,
                    'is_default' => $isDefault,
                    'enabled' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return (int) $db->lastInsertId();
            }
        );

        if ($newId > 0) {
            $syncRes = $this->syncService->syncUpstream([
                'id' => $newId,
                'type' => $type,
                'name' => $name,
                'url' => $url,
                'username' => $type === 'caldav' && $username !== '' ? $username : null,
                'password_enc' => $passwordEnc,
            ], true);

            if ($syncRes['status'] === 'error') {
                $this->flash(
                    'warning',
                    sprintf('已保存上游「%s」，但首次同步失败（定时任务后续将重试）：%s', $name, $syncRes['error'] ?? '')
                );
            } else {
                $extraNote = !empty($syncRes['resolved_url'])
                    ? '（已自动发现日历集合：' . $syncRes['resolved_url'] . '）'
                    : '';
                $this->flash(
                    'success',
                    sprintf('已添加上游「%s」并缓存 %d 条事件。%s', $name, $syncRes['event_count'], $extraNote)
                );
            }
        } else {
            $this->flash('success', sprintf('已添加上游日历「%s」。', $name));
        }

        return Response::redirect('/');
    }

    /**
     * WebUI AJAX: validates CalDAV credentials and lists all VEVENT calendars on the server.
     */
    public function discoverUpstreams(Request $request): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::json(['ok' => false, 'error' => '登录已失效，请刷新页面重新登录。'], 401);
        }
        if (!$this->verifyCsrf($request->post('csrf'))) {
            return Response::json(['ok' => false, 'error' => 'CSRF 校验失败，请刷新页面后重试。'], 403);
        }

        $url = trim($request->post('url'));
        $username = trim($request->post('username'));
        $password = $request->post('password');

        if (!$this->isHttpUrl($url)) {
            return Response::json(['ok' => false, 'error' => '请输入有效的 http:// 或 https:// CalDAV 地址。'], 422);
        }

        $result = $this->syncService->discoverCalDavCollectionsDetailed(
            $url,
            $username !== '' ? $username : null,
            $password !== '' ? $password : null
        );

        if (!$result['ok']) {
            return Response::json([
                'ok' => false,
                'status' => $result['status'],
                'error' => $result['error'] ?? 'CalDAV 验证失败。',
            ], 200);
        }

        $existing = [];
        foreach ($this->fetchUpstreams((int) $user['id']) as $up) {
            $existing[$this->urlKey((string) $up['url'])] = true;
        }

        $collections = [];
        $autoIdx = 0;
        foreach ($result['collections'] as $col) {
            $suggested = $this->normalizeHex((string) ($col['color'] ?? ''));
            if ($suggested === null) {
                $cid = self::AUTO_COLOR_ORDER[$autoIdx % count(self::AUTO_COLOR_ORDER)];
                $suggested = self::COLOR_PRESETS[$cid];
                $autoIdx++;
            }
            $collections[] = [
                'url' => $col['url'],
                'display_name' => $col['display_name'],
                'upstream_color' => $col['color'],
                'suggested_color' => $suggested,
                'is_birthday' => $col['is_birthday'],
                'already_added' => isset($existing[$this->urlKey($col['url'])]),
            ];
        }

        return Response::json(['ok' => true, 'collections' => $collections]);
    }

    /**
     * WebUI AJAX: imports multiple discovered CalDAV calendars as separate upstreams in one transaction.
     */
    public function createUpstreamsBatch(Request $request): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::json(['ok' => false, 'error' => '登录已失效，请刷新页面重新登录。'], 401);
        }
        if (!$this->verifyCsrf($request->post('csrf'))) {
            return Response::json(['ok' => false, 'error' => 'CSRF 校验失败，请刷新页面后重试。'], 403);
        }

        $userId = (int) $user['id'];
        $username = trim($request->post('username'));
        $password = $request->post('password');
        $decoded = json_decode($request->post('items'), true);
        if (!is_array($decoded) || $decoded === []) {
            return Response::json(['ok' => false, 'error' => '未选择任何日历。'], 422);
        }
        if (count($decoded) > 50) {
            return Response::json(['ok' => false, 'error' => '一次最多导入 50 个日历。'], 422);
        }

        $existing = [];
        $hasDefault = false;
        foreach ($this->fetchUpstreams($userId) as $up) {
            $existing[$this->urlKey((string) $up['url'])] = true;
            if ($up['type'] === 'caldav' && (int) $up['is_default'] === 1) {
                $hasDefault = true;
            }
        }

        $items = [];
        $explicitDefault = false;
        foreach ($decoded as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $url = trim((string) ($raw['url'] ?? ''));
            if (!$this->isHttpUrl($url) || isset($existing[$this->urlKey($url)])) {
                continue;
            }
            $existing[$this->urlKey($url)] = true;
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                $name = rawurldecode(basename(rtrim((string) parse_url($url, PHP_URL_PATH), '/'))) ?: 'CalDAV';
            }
            if (mb_strlen($name) > 120) {
                $name = mb_substr($name, 0, 120);
            }
            [$colorId, $bgColor] = $this->resolveColor('', (string) ($raw['background_color'] ?? ''));
            $isBirthday = !empty($raw['is_birthday']);
            $isDefault = !$isBirthday && !empty($raw['is_default']) && !$explicitDefault;
            if ($isDefault) {
                $explicitDefault = true;
            }
            $items[] = [
                'url' => $url,
                'name' => $name,
                'color_id' => $colorId,
                'background_color' => $bgColor,
                'is_default' => $isDefault ? 1 : 0,
                'is_birthday' => $isBirthday,
            ];
        }

        if ($items === []) {
            return Response::json(['ok' => false, 'error' => '所选日历均已添加或地址无效。'], 422);
        }

        // Ensure the user ends up with a default writable calendar
        if (!$explicitDefault && !$hasDefault) {
            foreach ($items as $i => $it) {
                if (!$it['is_birthday']) {
                    $items[$i]['is_default'] = 1;
                    $explicitDefault = true;
                    break;
                }
            }
        }

        $passwordEnc = $password !== '' ? $this->crypto->encrypt($password) : null;
        $usernameVal = $username !== '' ? $username : null;
        $now = Database::nowUtc();

        $inserted = $this->db->transactional(
            function (Connection $db) use ($userId, $items, $explicitDefault, $usernameVal, $passwordEnc, $now): array {
                if ($explicitDefault) {
                    $db->update('upstreams', ['is_default' => 0], ['user_id' => $userId]);
                }
                $rows = [];
                foreach ($items as $it) {
                    $db->insert('upstreams', [
                        'user_id' => $userId,
                        'type' => 'caldav',
                        'name' => $it['name'],
                        'url' => $it['url'],
                        'username' => $usernameVal,
                        'password_enc' => $passwordEnc,
                        'color_id' => $it['color_id'],
                        'background_color' => $it['background_color'],
                        'is_default' => $it['is_default'],
                        'enabled' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $rows[] = [
                        'id' => (int) $db->lastInsertId(),
                        'type' => 'caldav',
                        'name' => $it['name'],
                        'url' => $it['url'],
                        'username' => $usernameVal,
                        'password_enc' => $passwordEnc,
                    ];
                }
                return $rows;
            }
        );

        $totalEvents = 0;
        $failed = [];
        foreach ($inserted as $row) {
            $res = $this->syncService->syncUpstream($row, true);
            if ($res['status'] === 'error') {
                $failed[] = $row['name'] . '：' . ($res['error'] ?? '');
            } else {
                $totalEvents += (int) $res['event_count'];
            }
        }

        if ($failed !== []) {
            $this->flash('warning', sprintf(
                '已导入 %d 个 CalDAV 日历（缓存 %d 条事件），以下日历首次同步失败，定时任务将重试：%s',
                count($inserted),
                $totalEvents,
                implode('；', $failed)
            ));
        } else {
            $this->flash('success', sprintf('已导入 %d 个 CalDAV 日历并缓存 %d 条事件。', count($inserted), $totalEvents));
        }

        return Response::json(['ok' => true, 'added' => count($inserted), 'event_count' => $totalEvents]);
    }

    /**
     * Resolves a (color_id, background_color) pair: preset id wins if hex is empty;
     * a valid custom #RRGGBB is kept verbatim with the nearest preset as color_id.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveColor(string $colorId, string $hex): array
    {
        $norm = $this->normalizeHex($hex);
        if ($norm !== null) {
            $presetId = array_search($norm, self::COLOR_PRESETS, true);
            return [$presetId !== false ? (string) $presetId : $this->closestColorId($norm), $norm];
        }
        if (isset(self::COLOR_PRESETS[$colorId])) {
            return [$colorId, self::COLOR_PRESETS[$colorId]];
        }
        return ['16', self::COLOR_PRESETS['16']];
    }

    private function normalizeHex(string $value): ?string
    {
        $v = ltrim(trim($value), '#');
        if (preg_match('/^[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/', $v) === 1) {
            return '#' . strtolower(substr($v, 0, 6));
        }
        if (preg_match('/^([0-9a-fA-F])([0-9a-fA-F])([0-9a-fA-F])$/', $v, $m) === 1) {
            return strtolower('#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3]);
        }
        return null;
    }

    private function closestColorId(string $hex): string
    {
        $rgb = sscanf($hex, '#%02x%02x%02x');
        $best = '16';
        $bestDist = PHP_INT_MAX;
        foreach (self::COLOR_PRESETS as $id => $presetHex) {
            $p = sscanf($presetHex, '#%02x%02x%02x');
            $d = ($rgb[0] - $p[0]) ** 2 + ($rgb[1] - $p[1]) ** 2 + ($rgb[2] - $p[2]) ** 2;
            if ($d < $bestDist) {
                $bestDist = $d;
                $best = (string) $id;
            }
        }
        return $best;
    }

    private function paletteJson(): string
    {
        $out = [];
        foreach (self::COLOR_PRESETS as $id => $hex) {
            $out[] = ['id' => (string) $id, 'hex' => $hex, 'label' => self::COLOR_LABELS[(string) $id] ?? ('#' . $id)];
        }
        return (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    private function isHttpUrl(string $url): bool
    {
        return preg_match('#^https?://[^\s/]+#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function urlKey(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])) {
            return strtolower(rtrim(trim($url), '/'));
        }
        return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . rtrim(rawurldecode($parts['path'] ?? ''), '/');
    }

    /**
     * Updates an existing upstream's display name and color (and bumps updated_at so PSV refreshes ctag/etag).
     *
     * @param array<string, string> $params
     */
    public function updateUpstream(Request $request, array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::redirect('/');
        }
        if (!$this->verifyCsrf($request->post('csrf'))) {
            return Response::html('Invalid CSRF token', 403);
        }

        $id = (int) ($params['id'] ?? 0);
        $userId = (int) $user['id'];
        $name = trim($request->post('name'));
        if ($id <= 0 || $name === '') {
            $this->flash('danger', '日历名称不能为空。');
            return Response::redirect('/');
        }
        if (mb_strlen($name) > 120) {
            $name = mb_substr($name, 0, 120);
        }

        $rawColorId = trim($request->post('color_id'));
        $rawBgColor = trim($request->post('background_color'));
        if ($rawBgColor === '' && $rawColorId !== '' && !isset(self::COLOR_PRESETS[$rawColorId])) {
            $this->flash('danger', '颜色编号不合法，请重新选择。');
            return Response::redirect('/');
        }
        if ($rawBgColor !== '' && $this->normalizeHex($rawBgColor) === null) {
            $this->flash('danger', '自定义颜色格式不合法（需为 #RRGGBB）。');
            return Response::redirect('/');
        }

        [$colorId, $bgColor] = $this->resolveColor($rawColorId, $rawBgColor);

        $existing = $this->db->createQueryBuilder()
            ->select('id')
            ->from('upstreams')
            ->where('id = :id')
            ->andWhere('user_id = :uid')
            ->setParameter('id', $id)
            ->setParameter('uid', $userId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        if (!is_array($existing)) {
            $this->flash('danger', '未找到对应的上游日历。');
            return Response::redirect('/');
        }

        $this->db->update('upstreams', [
            'name' => $name,
            'color_id' => $colorId,
            'background_color' => $bgColor,
            'updated_at' => Database::nowUtc(),
        ], [
            'id' => $id,
            'user_id' => $userId,
        ]);

        $this->flash('success', sprintf('已更新上游日历「%s」（%s），PS Vita 下次同步时将自动刷新。', $name, $bgColor));
        return Response::redirect('/');
    }

    /**
     * Triggers an immediate upstream sync (CalDAV or ICS) for a single upstream owned by the signed-in user.
     *
     * @param array<string, string> $params
     */
    public function syncUpstream(Request $request, array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null || !$this->verifyCsrf($request->post('csrf'))) {
            return Response::redirect('/');
        }

        $upstream = $this->db->createQueryBuilder()
            ->select('*')
            ->from('upstreams')
            ->where('id = :id')
            ->andWhere('user_id = :uid')
            ->setParameter('id', (int) ($params['id'] ?? 0))
            ->setParameter('uid', (int) $user['id'])
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        if (!is_array($upstream)) {
            $this->flash('danger', '未找到对应的上游日历。');
            return Response::redirect('/');
        }

        $res = $this->syncService->syncUpstream($upstream, true);
        if ($res['status'] === 'error') {
            $this->flash('danger', '同步失败：' . ($res['error'] ?? '未知错误'));
        } else {
            $extraNote = !empty($res['resolved_url'])
                ? '（已自动修正为日历集合地址：' . $res['resolved_url'] . '）'
                : '';
            $this->flash(
                'success',
                sprintf('已同步「%s」：%d 条事件已更新至本地缓存。%s', $res['name'], $res['event_count'], $extraNote)
            );
        }

        return Response::redirect('/');
    }

    /**
     * @param array<string, string> $params
     */
    public function deleteUpstream(Request $request, array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null || !$this->verifyCsrf($request->post('csrf'))) {
            return Response::redirect('/');
        }

        $id = (int) ($params['id'] ?? 0);
        $deleted = $this->db->delete('upstreams', [
            'id' => $id,
            'user_id' => (int) $user['id'],
        ]);

        if ($deleted > 0) {
            $this->db->delete('upstream_sync_state', ['upstream_id' => $id]);
            $this->db->delete('cached_events', ['upstream_id' => $id]);
            $this->flash('success', '已删除上游日历及本地缓存。');
        }

        return Response::redirect('/');
    }

    /**
     * @param array<string, string> $params
     */
    public function setDefaultUpstream(Request $request, array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null || !$this->verifyCsrf($request->post('csrf'))) {
            return Response::redirect('/');
        }

        $userId = (int) $user['id'];
        $id = (int) ($params['id'] ?? 0);

        $this->db->transactional(static function (Connection $db) use ($userId, $id): void {
            $db->update('upstreams', ['is_default' => 0], ['user_id' => $userId]);
            $db->update('upstreams', [
                'is_default' => 1,
                'updated_at' => Database::nowUtc(),
            ], [
                'id' => $id,
                'user_id' => $userId,
                'type' => 'caldav',
            ]);
        });

        $this->flash('success', '已更新默认写入日历。');
        return Response::redirect('/');
    }

    /**
     * @param array<string, string> $params
     */
    public function revokeToken(Request $request, array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null || !$this->verifyCsrf($request->post('csrf'))) {
            return Response::redirect('/');
        }

        $this->db->update('oauth_tokens', [
            'revoked' => 1,
            'updated_at' => Database::nowUtc(),
        ], [
            'id' => (int) ($params['id'] ?? 0),
            'user_id' => (int) $user['id'],
        ]);

        $this->flash('success', '已吊销该设备的访问凭据。');
        return Response::redirect('/');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentUser(): ?array
    {
        $uid = $_SESSION['user_id'] ?? null;
        if (!is_int($uid) && !is_numeric($uid)) {
            return null;
        }
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('users')
            ->where('id = :id')
            ->setParameter('id', (int) $uid)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchUpstreams(int $userId): array
    {
        return $this->db->createQueryBuilder()
            ->select('*')
            ->from('upstreams')
            ->where('user_id = :uid')
            ->orderBy('is_default', 'DESC')
            ->addOrderBy('id', 'ASC')
            ->setParameter('uid', $userId)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchActiveTokens(int $userId): array
    {
        return $this->db->createQueryBuilder()
            ->select('id', 'client_id', 'created_at', 'expires_at')
            ->from('oauth_tokens')
            ->where('user_id = :uid')
            ->andWhere('revoked = :revoked')
            ->orderBy('id', 'DESC')
            ->setParameter('uid', $userId)
            ->setParameter('revoked', 0)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPairingSession(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('pairing_sessions')
            ->where('pairing_token = :tok')
            ->setParameter('tok', $token)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    private function markPairingExpired(int $id): void
    {
        $this->db->update('pairing_sessions', [
            'status' => 'expired',
            'updated_at' => Database::nowUtc(),
        ], [
            'id' => $id,
        ]);
    }

    private function isExpired(string $isoTime): bool
    {
        $ts = strtotime($isoTime);
        return $ts !== false && $ts < time();
    }

    private function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(20));
        }
        return (string) $_SESSION['csrf_token'];
    }

    private function verifyCsrf(string $provided): bool
    {
        $expected = (string) ($_SESSION['csrf_token'] ?? '');
        return $expected !== '' && hash_equals($expected, $provided);
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['flash'] = ['type' => $type, 'message' => $message];
    }

    private function consumeFlashHtml(): string
    {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        if (!is_array($flash) || empty($flash['message'])) {
            return '';
        }
        $type = in_array($flash['type'] ?? '', ['success', 'warning', 'danger', 'info'], true)
            ? (string) $flash['type']
            : 'info';
        return '<div class="alert alert-' . $type . ' alert-dismissible fade show" role="alert">'
            . $this->e((string) $flash['message'])
            . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>'
            . '</div>';
    }

    /**
     * @param array<string, mixed>|null $user
     */
    private function renderLayout(string $title, string $content, ?array $user): string
    {
        $navRight = '';
        if ($user !== null) {
            $navRight = '<div class="d-flex align-items-center gap-3">'
                . '<span class="navbar-text text-white-50 small">GitHub: <strong class="text-white">'
                . $this->e((string) $user['github_login']) . '</strong></span>'
                . '<form method="POST" action="/auth/logout" class="m-0">'
                . '<button class="btn btn-outline-light btn-sm" type="submit">退出</button>'
                . '</form></div>';
        }

        return '<!doctype html><html lang="zh-CN"><head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $this->e($title) . '</title>'
            . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">'
            . '</head><body class="bg-light">'
            . '<nav class="navbar navbar-dark bg-black shadow-sm mb-4">'
            . '<div class="container">'
            . '<a class="navbar-brand fw-bold" href="/">PSVCal</a>'
            . $navRight
            . '</div></nav>'
            . '<main class="container pb-5">' . $content . '</main>'
            . '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>'
            . '</body></html>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
