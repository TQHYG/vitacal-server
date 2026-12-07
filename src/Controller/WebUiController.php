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
    /** @var array<string, string> */
    private const COLOR_PRESETS = [
        '16' => '#4986e7',
        '7' => '#42d692',
        '2' => '#d06b64',
        '17' => '#9a9cff',
        '9' => '#7bd148',
        '22' => '#f691b2',
        '14' => '#9fe1e7',
    ];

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
                    . '<span class="rounded-circle d-inline-block" style="width:12px;height:12px;background:' . $this->e((string) $up['background_color']) . '"></span>'
                    . '<strong>' . $this->e((string) $up['name']) . '</strong> ' . $badge
                    . '</div>'
                    . '<div class="small text-body-secondary text-break mt-1">' . $this->e((string) $up['url']) . '</div>'
                    . $syncInfoHtml
                    . '</div>'
                    . '<div class="d-flex gap-1">'
                    . $extraActionBtn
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

        $colorOptions = '';
        foreach (self::COLOR_PRESETS as $cid => $hex) {
            $cidStr = (string) $cid;
            $colorOptions .= '<option value="' . $this->e($cidStr) . '">Color #' . $this->e($cidStr) . ' (' . $this->e($hex) . ')</option>';
        }

        $body = $flashHtml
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
            . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-type">上游类型</label>'
            . '<select class="form-select" id="up-type" name="type">'
            . '<option value="caldav">CalDAV（读写）</option>'
            . '<option value="ics">ICS / Webcal（只读定时订阅）</option>'
            . '</select>'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-name">日历名称</label>'
            . '<input class="form-control" id="up-name" type="text" name="name" required placeholder="例如：个人日历 / 节假日订阅">'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-url">日历地址 (URL)</label>'
            . '<input class="form-control" id="up-url" type="url" name="url" required placeholder="https://example.com/calendar.ics">'
            . '<div class="form-text">支持 https://、http:// 或 webcal:// 链接。</div>'
            . '</div>'
            . '<div id="caldav-only-fields">'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-user">CalDAV 用户名</label>'
            . '<input class="form-control" id="up-user" type="text" name="username" placeholder="可选">'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-pass">CalDAV 密码 / 应用专用密码</label>'
            . '<input class="form-control" id="up-pass" type="password" name="password" placeholder="经 AES-256-GCM 加密存储">'
            . '</div>'
            . '<div class="form-check mb-3">'
            . '<input class="form-check-input" id="up-default" type="checkbox" name="is_default" value="1">'
            . '<label class="form-check-label" for="up-default">设为默认写入日历</label>'
            . '</div>'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label" for="up-color">显示颜色</label>'
            . '<select class="form-select" id="up-color" name="color_id">' . $colorOptions . '</select>'
            . '</div>'
            . '<button class="btn btn-primary w-100" type="submit">保存上游日历</button>'
            . '</form>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '<script>'
            . 'document.addEventListener("DOMContentLoaded", function () {'
            . '  var sel = document.getElementById("up-type");'
            . '  var box = document.getElementById("caldav-only-fields");'
            . '  function toggle() { box.style.display = sel.value === "caldav" ? "block" : "none"; }'
            . '  sel.addEventListener("change", toggle);'
            . '  toggle();'
            . '});'
            . '</script>';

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
        $colorId = $request->post('color_id', '16');
        $bgColor = self::COLOR_PRESETS[$colorId] ?? '#4986e7';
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
            . '<nav class="navbar navbar-dark bg-primary shadow-sm mb-4">'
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
