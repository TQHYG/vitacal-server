<?php

declare(strict_types=1);

namespace PsvCal\Controller;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use PDO;
use PsvCal\Config;
use PsvCal\Database;
use PsvCal\Http\Request;
use PsvCal\Http\Response;

/**
 * Emulates Google OAuth 2.0 endpoints for PS Vita's native Calendar app.
 * Strictly avoids modern JS on /o/oauth2/auth for PS Vita WebKit compatibility.
 */
final class GoogleOAuthController
{
    public function __construct(
        private Config $config,
        private PDO $pdo
    ) {
    }

    public function authorize(Request $request): Response
    {
        $existingToken = trim($request->query('pairing_token'));

        if ($existingToken !== '') {
            $session = $this->findPairingByToken($existingToken);
            if ($session === null) {
                return $this->renderVitaMessage(
                    '配对会话不存在 / Pairing Not Found',
                    '当前配对二维码已失效，请返回日历重新发起登录。',
                    404
                );
            }
        } else {
            $session = $this->createPairingSession($request);
        }

        if ($this->isExpired((string) $session['expires_at']) || $session['status'] === 'expired') {
            $this->markPairingExpired((int) $session['id']);
            return $this->renderVitaMessage(
                '二维码已过期 / Pairing Expired',
                '配对二维码已超时，请点击下方按钮重新生成。',
                200,
                '<p><a href="' . $this->e($request->path() . ($request->queryString() !== '' ? '?' . $request->queryString() : '')) . '">重新生成二维码 / Retry</a></p>'
            );
        }

        if ($session['status'] === 'approved' && !empty($session['auth_code'])) {
            return $this->deliverAuthCode($session);
        }

        if ($session['status'] === 'consumed') {
            return $this->renderVitaMessage(
                '已完成授权 / Already Completed',
                '此配对码已被使用，请返回 PS Vita 日历等待同步。'
            );
        }

        return $this->renderVitaQrPage($request->path(), $session);
    }

    public function qrImage(Request $request): Response
    {
        $token = trim($request->query('token'));
        if ($token === '' || !preg_match('/^[a-f0-9]{32,64}$/', $token)) {
            return new Response(400, 'Invalid token', ['Content-Type' => 'text/plain']);
        }

        $pairUrl = rtrim($this->config->get('APP_URL', 'https://psvcal.tqhyg.net'), '/') . '/pair/' . $token;

        $options = new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => false,
            'imageTransparent' => false,
            'eccLevel' => EccLevel::M,
            'scale' => 6,
            'quietzoneSize' => 2,
        ]);

        $png = (new QRCode($options))->render($pairUrl);
        if (!is_string($png)) {
            return new Response(500, 'QR generation failed', ['Content-Type' => 'text/plain']);
        }

        return Response::binary($png, 'image/png');
    }

    public function token(Request $request): Response
    {
        $grantType = trim($request->post('grant_type'));
        if ($grantType === '') {
            $json = $request->jsonBody();
            if (is_array($json) && isset($json['grant_type'])) {
                $grantType = trim((string) $json['grant_type']);
            }
        }

        return match ($grantType) {
            'authorization_code' => $this->handleAuthCodeGrant($request),
            'refresh_token' => $this->handleRefreshTokenGrant($request),
            default => Response::json([
                'error' => 'unsupported_grant_type',
                'error_description' => 'Unsupported grant_type: ' . $grantType,
            ], 400),
        };
    }

    public function userinfo(Request $request): Response
    {
        $accessToken = $request->bearerToken();
        if ($accessToken === null) {
            return Response::googleError(401, 'Missing access token.', 'authError');
        }

        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.github_login, u.email, u.display_name
             FROM oauth_tokens t
             JOIN users u ON u.id = t.user_id
             WHERE t.access_token = :tok AND t.revoked = 0
             LIMIT 1'
        );
        $stmt->execute([':tok' => $accessToken]);
        $user = $stmt->fetch();

        if (!is_array($user)) {
            return Response::googleError(401, 'Invalid credentials.', 'authError');
        }

        $email = !empty($user['email'])
            ? (string) $user['email']
            : ((string) $user['github_login'] . '@users.psvcal.tqhyg.net');

        return Response::json([
            'id' => (string) $user['id'],
            'email' => $email,
            'verified_email' => true,
            'name' => (string) ($user['display_name'] ?: $user['github_login']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function createPairingSession(Request $request): array
    {
        $ttl = max(60, $this->config->getInt('PAIRING_TTL_SECONDS', 600));
        $now = Database::nowUtc();
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl);
        $pairingToken = bin2hex(random_bytes(20));
        $userCode = strtoupper(substr(bin2hex(random_bytes(4)), 0, 4) . '-' . substr(bin2hex(random_bytes(4)), 0, 4));

        $stmt = $this->pdo->prepare(
            'INSERT INTO pairing_sessions
                (pairing_token, user_code, client_id, redirect_uri, scope, state, status, expires_at, created_at, updated_at)
             VALUES
                (:token, :ucode, :cid, :ruri, :scope, :state, "pending", :exp, :now, :now)'
        );
        $stmt->execute([
            ':token' => $pairingToken,
            ':ucode' => $userCode,
            ':cid' => $request->query('client_id') ?: null,
            ':ruri' => $request->query('redirect_uri') ?: null,
            ':scope' => $request->query('scope') ?: null,
            ':state' => $request->query('state') ?: null,
            ':exp' => $expiresAt,
            ':now' => $now,
        ]);

        return $this->findPairingByToken($pairingToken) ?? [
            'id' => (int) $this->pdo->lastInsertId(),
            'pairing_token' => $pairingToken,
            'user_code' => $userCode,
            'client_id' => $request->query('client_id'),
            'redirect_uri' => $request->query('redirect_uri'),
            'scope' => $request->query('scope'),
            'state' => $request->query('state'),
            'status' => 'pending',
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param array<string, mixed> $session
     */
    private function renderVitaQrPage(string $authPath, array $session): Response
    {
        $token = (string) $session['pairing_token'];
        $userCode = (string) $session['user_code'];
        $pollUrl = $authPath . '?pairing_token=' . rawurlencode($token);
        $qrImgUrl = '/o/oauth2/qr?token=' . rawurlencode($token);
        $pairUrl = rtrim($this->config->get('APP_URL', 'https://psvcal.tqhyg.net'), '/') . '/pair/' . $token;

        // Strictly zero JavaScript for legacy PS Vita WebKit compatibility
        $html = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
            . '<html><head>'
            . '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
            . '<meta http-equiv="refresh" content="3;url=' . $this->e($pollUrl) . '">'
            . '<title>PSVCal Sign In</title>'
            . '<style type="text/css">'
            . 'body{font-family:sans-serif;background:#101820;color:#f2f5f7;margin:0;padding:16px;text-align:center;}'
            . '.box{background:#1b2836;border:1px solid #2e455c;padding:16px;margin:0 auto;max-width:520px;}'
            . 'h1{font-size:20px;margin:0 0 8px 0;}'
            . 'p{font-size:14px;line-height:1.5;margin:8px 0;}'
            . '.qr{background:#ffffff;padding:8px;display:inline-block;margin:10px 0;}'
            . '.code{font-size:22px;font-weight:bold;letter-spacing:2px;color:#5fd1ff;margin:8px 0;}'
            . '.url{font-size:12px;color:#b8c7d4;word-break:break-all;}'
            . '.btn{background:#2d7dd2;color:#ffffff;border:none;padding:10px 20px;font-size:15px;}'
            . '</style></head><body>'
            . '<div class="box">'
            . '<h1>PSVCal 扫码配对</h1>'
            . '<p>请使用手机扫描下方二维码，登录 GitHub 并确认绑定您的日历账号。</p>'
            . '<div class="qr"><img src="' . $this->e($qrImgUrl) . '" width="180" height="180" alt="Pairing QR"></div>'
            . '<div class="code">' . $this->e($userCode) . '</div>'
            . '<p class="url">' . $this->e($pairUrl) . '</p>'
            . '<p>页面每 3 秒自动检测配对状态…</p>'
            . '<form method="GET" action="' . $this->e($authPath) . '">'
            . '<input type="hidden" name="pairing_token" value="' . $this->e($token) . '">'
            . '<input class="btn" type="submit" value="立即刷新状态 / Refresh">'
            . '</form>'
            . '</div></body></html>';

        return Response::html($html);
    }

    /**
     * Delivers authorization code according to original redirect_uri (302 redirect or Google OOB title page).
     *
     * @param array<string, mixed> $session
     */
    private function deliverAuthCode(array $session): Response
    {
        $code = (string) $session['auth_code'];
        $redirectUri = trim((string) ($session['redirect_uri'] ?? ''));
        $state = trim((string) ($session['state'] ?? ''));

        // Legacy Google OOB flow (very common in 2013-era clients)
        if ($redirectUri === '' || str_starts_with(strtolower($redirectUri), 'urn:ietf:wg:oauth:2.0:oob')) {
            $html = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
                . '<html><head>'
                . '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
                . '<title>Success code=' . $this->e($code) . '</title>'
                . '<style type="text/css">body{font-family:sans-serif;background:#101820;color:#f2f5f7;padding:24px;text-align:center;}'
                . 'input{font-size:16px;padding:8px;width:85%;max-width:460px;text-align:center;}</style>'
                . '</head><body>'
                . '<h1>授权成功 / Authorization Successful</h1>'
                . '<p>如果日历应用未自动关闭此页面，请复制以下授权码：</p>'
                . '<p><input type="text" readonly="readonly" value="' . $this->e($code) . '"></p>'
                . '</body></html>';
            return Response::html($html);
        }

        $params = ['code' => $code];
        if ($state !== '') {
            $params['state'] = $state;
        }
        $sep = str_contains($redirectUri, '?') ? '&' : '?';
        $target = $redirectUri . $sep . http_build_query($params);

        $fallbackHtml = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
            . '<html><head>'
            . '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
            . '<meta http-equiv="refresh" content="0;url=' . $this->e($target) . '">'
            . '<title>Redirecting...</title></head><body>'
            . '<p>配对成功，正在返回日历应用…</p>'
            . '<p><a href="' . $this->e($target) . '">点击此处继续 / Continue</a></p>'
            . '</body></html>';

        return Response::redirect($target, 302, $fallbackHtml);
    }

    private function handleAuthCodeGrant(Request $request): Response
    {
        $code = trim($request->post('code'));
        if ($code === '') {
            return Response::json([
                'error' => 'invalid_request',
                'error_description' => 'Missing authorization code.',
            ], 400);
        }

        $stmt = $this->pdo->prepare('SELECT * FROM pairing_sessions WHERE auth_code = :code LIMIT 1');
        $stmt->execute([':code' => $code]);
        $session = $stmt->fetch();

        if (!is_array($session) || $session['status'] !== 'approved' || empty($session['user_id'])) {
            return Response::json([
                'error' => 'invalid_grant',
                'error_description' => 'Invalid or already used authorization code.',
            ], 400);
        }

        if ($this->isExpired((string) $session['expires_at'])) {
            $this->markPairingExpired((int) $session['id']);
            return Response::json([
                'error' => 'invalid_grant',
                'error_description' => 'Authorization code expired.',
            ], 400);
        }

        $now = Database::nowUtc();
        $ttl = max(300, $this->config->getInt('ACCESS_TOKEN_TTL_SECONDS', 3600));
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl);
        $accessToken = 'ya29.psvcal_' . bin2hex(random_bytes(24));
        $refreshToken = '1//psvcal_' . bin2hex(random_bytes(24));

        $this->pdo->beginTransaction();
        try {
            $upd = $this->pdo->prepare(
                'UPDATE pairing_sessions SET status = "consumed", updated_at = :now WHERE id = :id'
            );
            $upd->execute([':now' => $now, ':id' => (int) $session['id']]);

            $ins = $this->pdo->prepare(
                'INSERT INTO oauth_tokens
                    (user_id, client_id, access_token, refresh_token, scope, expires_at, revoked, created_at, updated_at)
                 VALUES
                    (:uid, :cid, :at, :rt, :scope, :exp, 0, :now, :now)'
            );
            $ins->execute([
                ':uid' => (int) $session['user_id'],
                ':cid' => $session['client_id'] ?? ($request->post('client_id') ?: null),
                ':at' => $accessToken,
                ':rt' => $refreshToken,
                ':scope' => $session['scope'] ?? 'https://www.googleapis.com/auth/calendar',
                ':exp' => $expiresAt,
                ':now' => $now,
            ]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return Response::json([
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'refresh_token' => $refreshToken,
            'scope' => $session['scope'] ?? 'https://www.googleapis.com/auth/calendar',
        ]);
    }

    private function handleRefreshTokenGrant(Request $request): Response
    {
        $refreshToken = trim($request->post('refresh_token'));
        if ($refreshToken === '') {
            return Response::json([
                'error' => 'invalid_request',
                'error_description' => 'Missing refresh_token.',
            ], 400);
        }

        $stmt = $this->pdo->prepare(
            'SELECT * FROM oauth_tokens WHERE refresh_token = :rt AND revoked = 0 LIMIT 1'
        );
        $stmt->execute([':rt' => $refreshToken]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            return Response::json([
                'error' => 'invalid_grant',
                'error_description' => 'Refresh token is invalid or revoked.',
            ], 400);
        }

        $ttl = max(300, $this->config->getInt('ACCESS_TOKEN_TTL_SECONDS', 3600));
        $now = Database::nowUtc();
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl);
        $newAccessToken = 'ya29.psvcal_' . bin2hex(random_bytes(24));

        $upd = $this->pdo->prepare(
            'UPDATE oauth_tokens SET access_token = :at, expires_at = :exp, updated_at = :now WHERE id = :id'
        );
        $upd->execute([
            ':at' => $newAccessToken,
            ':exp' => $expiresAt,
            ':now' => $now,
            ':id' => (int) $row['id'],
        ]);

        return Response::json([
            'access_token' => $newAccessToken,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'scope' => $row['scope'] ?? 'https://www.googleapis.com/auth/calendar',
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPairingByToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM pairing_sessions WHERE pairing_token = :tok LIMIT 1');
        $stmt->execute([':tok' => $token]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private function markPairingExpired(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE pairing_sessions SET status = "expired", updated_at = :now WHERE id = :id');
        $stmt->execute([':now' => Database::nowUtc(), ':id' => $id]);
    }

    private function isExpired(string $isoTime): bool
    {
        $ts = strtotime($isoTime);
        return $ts !== false && $ts < time();
    }

    private function renderVitaMessage(string $title, string $body, int $status = 200, string $extraHtml = ''): Response
    {
        $html = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
            . '<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
            . '<title>' . $this->e($title) . '</title>'
            . '<style type="text/css">body{font-family:sans-serif;background:#101820;color:#f2f5f7;padding:24px;text-align:center;}a{color:#5fd1ff;}</style>'
            . '</head><body><h1>' . $this->e($title) . '</h1><p>' . $this->e($body) . '</p>' . $extraHtml . '</body></html>';
        return Response::html($html, $status);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
