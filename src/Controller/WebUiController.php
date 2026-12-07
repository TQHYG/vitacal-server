<?php

declare(strict_types=1);

namespace PsvCal\Controller;

use PDO;
use PsvCal\Database;
use PsvCal\Http\Request;
use PsvCal\Http\Response;
use PsvCal\Support\Crypto;

/**
 * Phone/Desktop management WebUI for configuring CalDAV/ICS upstreams and confirming QR pairing.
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
        private PDO $pdo,
        private Crypto $crypto
    ) {
    }

    public function dashboard(Request $request): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::html($this->renderLayout(
                'PSVCal Bridge',
                '<div class="card">'
                . '<h1>PSVCal</h1>'
                . '<p>为 PS Vita 原生日历提供 CalDAV（双向同步）与 ICS/Webcal（只读订阅）桥接服务。</p>'
                . '<p><a class="btn" href="/auth/github">使用 GitHub 登录 / Sign in with GitHub</a></p>'
                . '</div>'
            ));
        }

        $userId = (int) $user['id'];
        $upstreams = $this->fetchUpstreams($userId);
        $tokens = $this->fetchActiveTokens($userId);
        $csrf = $this->csrfToken();

        $rowsHtml = '';
        if ($upstreams === []) {
            $rowsHtml = '<p class="muted">尚未配置任何上游日历。添加 CalDAV 或 ICS/Webcal 后，在 PS Vita 上刷新同步即可自动出现。</p>';
        } else {
            foreach ($upstreams as $up) {
                $id = (int) $up['id'];
                $isCalDav = $up['type'] === 'caldav';
                $isDefault = (int) $up['is_default'] === 1;
                $badge = $isCalDav
                    ? ($isDefault ? '<span class="badge primary">CalDAV · 默认写入</span>' : '<span class="badge">CalDAV · 可读写</span>')
                    : '<span class="badge ro">ICS · 只读</span>';

                $defaultBtn = ($isCalDav && !$isDefault)
                    ? '<form method="POST" action="/upstreams/' . $id . '/default" style="display:inline">'
                        . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
                        . '<button class="btn-sm" type="submit">设为默认写入</button></form> '
                    : '';

                $rowsHtml .= '<div class="item">'
                    . '<div class="item-head">'
                    . '<span class="dot" style="background:' . $this->e((string) $up['background_color']) . '"></span>'
                    . '<strong>' . $this->e((string) $up['name']) . '</strong> ' . $badge
                    . '</div>'
                    . '<div class="muted small">' . $this->e((string) $up['url']) . '</div>'
                    . '<div class="actions">'
                    . $defaultBtn
                    . '<form method="POST" action="/upstreams/' . $id . '/delete" style="display:inline">'
                    . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
                    . '<button class="btn-sm danger" type="submit">删除</button></form>'
                    . '</div></div>';
            }
        }

        $tokensHtml = '';
        if ($tokens === []) {
            $tokensHtml = '<p class="muted">暂无已配对的 PS Vita 设备。在 PSV 日历登录 Google 后扫描二维码即可配对。</p>';
        } else {
            foreach ($tokens as $tok) {
                $tid = (int) $tok['id'];
                $tokensHtml .= '<div class="item">'
                    . '<div><strong>Device #' . $tid . '</strong> <span class="muted small">创建于 ' . $this->e((string) $tok['created_at']) . '</span></div>'
                    . '<div class="actions">'
                    . '<form method="POST" action="/tokens/' . $tid . '/revoke" style="display:inline">'
                    . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
                    . '<button class="btn-sm danger" type="submit">吊销此设备</button></form>'
                    . '</div></div>';
            }
        }

        $colorOptions = '';
        foreach (self::COLOR_PRESETS as $cid => $hex) {
            $colorOptions .= '<option value="' . $this->e($cid) . '">Color #' . $this->e($cid) . ' (' . $this->e($hex) . ')</option>';
        }

        $body = '<div class="card">'
            . '<div class="topbar"><div>已登录：<strong>' . $this->e((string) $user['github_login']) . '</strong></div>'
            . '<form method="POST" action="/auth/logout"><button class="btn-sm" type="submit">退出登录</button></form></div>'
            . '<h2>我的日历上游</h2>'
            . $rowsHtml
            . '</div>'
            . '<div class="card">'
            . '<h2>添加新上游日历</h2>'
            . '<form method="POST" action="/upstreams">'
            . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
            . '<label>类型</label>'
            . '<select name="type"><option value="caldav">CalDAV（读写）</option><option value="ics">ICS / Webcal（只读）</option></select>'
            . '<label>显示名称</label>'
            . '<input type="text" name="name" required placeholder="例如：Nextcloud 个人日历 / 节假日订阅">'
            . '<label>日历集合 URL（CalDAV）或订阅地址（ICS/Webcal）</label>'
            . '<input type="url" name="url" required placeholder="https://dav.example.com/calendars/user/personal/">'
            . '<label>CalDAV 用户名（ICS 留空）</label>'
            . '<input type="text" name="username" placeholder="可选">'
            . '<label>CalDAV 密码 / 应用专用密码（AES-256-GCM 加密存储，ICS 留空）</label>'
            . '<input type="password" name="password" placeholder="可选">'
            . '<label>日历颜色</label>'
            . '<select name="color_id">' . $colorOptions . '</select>'
            . '<label><input type="checkbox" name="is_default" value="1"> 设为默认写入日历（仅 CalDAV 生效）</label>'
            . '<p><button class="btn" type="submit">保存上游</button></p>'
            . '</form>'
            . '</div>'
            . '<div class="card">'
            . '<h2>已配对设备</h2>'
            . $tokensHtml
            . '</div>';

        return Response::html($this->renderLayout('PSVCal 控制台', $body));
    }

    /**
     * @param array<string, string> $params
     */
    public function pairView(Request $request, array $params): Response
    {
        $token = trim($params['token'] ?? '');
        $session = $this->findPairingSession($token);
        if ($session === null) {
            return Response::html($this->renderLayout('配对失败', '<div class="card"><h1>配对码无效</h1><p>请重新在 PS Vita 上打开登录页面。</p></div>'), 404);
        }

        $user = $this->currentUser();
        if ($user === null) {
            $loginUrl = '/auth/github?next=' . rawurlencode('/pair/' . $token);
            return Response::redirect($loginUrl);
        }

        $csrf = $this->csrfToken();
        $body = '<div class="card">'
            . '<h1>确认配对 PS Vita</h1>'
            . '<p>当前账号：<strong>' . $this->e((string) $user['github_login']) . '</strong></p>'
            . '<p>配对确认码：<strong class="code">' . $this->e((string) $session['user_code']) . '</strong></p>'
            . '<p class="muted small">确认后，PS Vita 页面将在 3 秒内自动完成跳转并开始同步您在控制台配置的日历。</p>'
            . '<form method="POST" action="/pair/' . $this->e(rawurlencode($token)) . '/confirm">'
            . '<input type="hidden" name="csrf" value="' . $this->e($csrf) . '">'
            . '<button class="btn" type="submit">确认绑定到我的账号</button>'
            . '</form>'
            . '</div>';

        return Response::html($this->renderLayout('确认配对 PS Vita', $body));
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
        if ($session === null || $session['status'] !== 'pending') {
            return Response::html($this->renderLayout('配对不可用', '<div class="card"><h1>配对码已失效或已使用</h1><p><a href="/">返回控制台</a></p></div>'), 400);
        }

        $authCode = '4/psvcal_' . bin2hex(random_bytes(24));
        $upd = $this->pdo->prepare(
            'UPDATE pairing_sessions
             SET status = "approved", user_id = :uid, auth_code = :code, updated_at = :now
             WHERE id = :id'
        );
        $upd->execute([
            ':uid' => (int) $user['id'],
            ':code' => $authCode,
            ':now' => Database::nowUtc(),
            ':id' => (int) $session['id'],
        ]);

        return Response::html($this->renderLayout(
            '配对已确认',
            '<div class="card">'
            . '<h1>配对成功！</h1>'
            . '<p>请回到 PS Vita 屏幕，页面将在数秒内自动完成授权。</p>'
            . '<p><a class="btn" href="/">前往上游管理控制台</a></p>'
            . '</div>'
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
            return Response::html('Name and URL are required.', 400);
        }

        $passwordEnc = null;
        if ($type === 'caldav' && $password !== '') {
            $passwordEnc = $this->crypto->encrypt($password);
        }

        $now = Database::nowUtc();
        $this->pdo->beginTransaction();
        try {
            if ($isDefault === 1) {
                $clr = $this->pdo->prepare('UPDATE upstreams SET is_default = 0 WHERE user_id = :uid');
                $clr->execute([':uid' => $userId]);
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO upstreams
                    (user_id, type, name, url, username, password_enc, color_id, background_color, is_default, enabled, created_at, updated_at)
                 VALUES
                    (:uid, :type, :name, :url, :user, :penc, :cid, :bg, :def, 1, :now, :now)'
            );
            $ins->execute([
                ':uid' => $userId,
                ':type' => $type,
                ':name' => $name,
                ':url' => $url,
                ':user' => $type === 'caldav' && $username !== '' ? $username : null,
                ':penc' => $passwordEnc,
                ':cid' => $colorId,
                ':bg' => $bgColor,
                ':def' => $isDefault,
                ':now' => $now,
            ]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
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

        $stmt = $this->pdo->prepare('DELETE FROM upstreams WHERE id = :id AND user_id = :uid');
        $stmt->execute([':id' => (int) ($params['id'] ?? 0), ':uid' => (int) $user['id']]);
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

        $this->pdo->beginTransaction();
        try {
            $clr = $this->pdo->prepare('UPDATE upstreams SET is_default = 0 WHERE user_id = :uid');
            $clr->execute([':uid' => $userId]);

            $set = $this->pdo->prepare(
                'UPDATE upstreams SET is_default = 1, updated_at = :now WHERE id = :id AND user_id = :uid AND type = "caldav"'
            );
            $set->execute([':now' => Database::nowUtc(), ':id' => $id, ':uid' => $userId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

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

        $stmt = $this->pdo->prepare(
            'UPDATE oauth_tokens SET revoked = 1, updated_at = :now WHERE id = :id AND user_id = :uid'
        );
        $stmt->execute([
            ':now' => Database::nowUtc(),
            ':id' => (int) ($params['id'] ?? 0),
            ':uid' => (int) $user['id'],
        ]);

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
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => (int) $uid]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchUpstreams(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM upstreams WHERE user_id = :uid ORDER BY is_default DESC, id ASC');
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchActiveTokens(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, client_id, created_at, expires_at FROM oauth_tokens WHERE user_id = :uid AND revoked = 0 ORDER BY id DESC'
        );
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPairingSession(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM pairing_sessions WHERE pairing_token = :tok LIMIT 1');
        $stmt->execute([':tok' => $token]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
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

    private function renderLayout(string $title, string $content): string
    {
        return '<!doctype html><html lang="zh-CN"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $this->e($title) . '</title>'
            . '<style>'
            . 'body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;background:#0f172a;color:#e2e8f0;margin:0;padding:16px;}'
            . '.wrap{max-width:680px;margin:0 auto;}'
            . '.card{background:#1e293b;border:1px solid #334155;border-radius:10px;padding:18px;margin-bottom:16px;}'
            . '.topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;}'
            . 'h1,h2{margin:0 0 12px 0;font-size:20px;}'
            . 'label{display:block;font-size:13px;color:#cbd5e1;margin:10px 0 4px 0;}'
            . 'input[type=text],input[type=url],input[type=password],select{width:100%;box-sizing:border-box;padding:9px;border-radius:6px;border:1px solid #475569;background:#0f172a;color:#f8fafc;}'
            . '.btn{display:inline-block;background:#2563eb;color:#fff;text-decoration:none;border:none;border-radius:6px;padding:10px 16px;font-size:14px;cursor:pointer;}'
            . '.btn-sm{background:#334155;color:#f8fafc;border:none;border-radius:5px;padding:6px 10px;font-size:12px;cursor:pointer;}'
            . '.btn-sm.danger{background:#b91c1c;}'
            . '.item{border-top:1px solid #334155;padding:12px 0;}'
            . '.item-head{display:flex;align-items:center;gap:8px;}'
            . '.dot{width:12px;height:12px;border-radius:50%;display:inline-block;}'
            . '.badge{font-size:11px;padding:2px 7px;border-radius:999px;background:#334155;color:#cbd5e1;}'
            . '.badge.primary{background:#1d4ed8;color:#fff;}'
            . '.badge.ro{background:#0f766e;color:#ccfbf1;}'
            . '.muted{color:#94a3b8;}.small{font-size:12px;word-break:break-all;}'
            . '.actions{margin-top:8px;}.code{font-size:20px;letter-spacing:2px;color:#38bdf8;}'
            . '</style></head><body><div class="wrap">' . $content . '</div></body></html>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
