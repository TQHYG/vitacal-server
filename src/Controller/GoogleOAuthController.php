<?php

declare(strict_types=1);

namespace PsvCal\Controller;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Doctrine\DBAL\Connection;
use PsvCal\Config;
use PsvCal\Database;
use PsvCal\Http\Request;
use PsvCal\Http\Response;

/**
 * Emulates Google OAuth 2.0 endpoints for PS Vita's native Calendar app.
 * Uses simplified pseudo-Bootstrap CSS + ES5 XMLHttpRequest polling for PS Vita WebKit compatibility.
 */
final class GoogleOAuthController
{
    public function __construct(
        private Config $config,
        private Connection $db
    ) {
    }

    public function authorize(Request $request): Response
    {
        $existingToken = trim($request->query('pairing_token'));

        if ($existingToken !== '') {
            $session = $this->findPairingByToken($existingToken);
            if ($session === null) {
                return $this->renderVitaMessage(
                    '配对会话不存在',
                    '当前配对二维码已失效，请返回日历重新发起登录。',
                    404
                );
            }
        } else {
            $session = $this->createPairingSession($request);
        }

        if ($this->isExpired((string) $session['expires_at']) || $session['status'] === 'expired') {
            $this->markPairingExpired((int) $session['id']);
            $retryQuery = array_filter([
                'redirect_uri' => (string) ($session['redirect_uri'] ?? ''),
                'response_type' => 'code',
                'client_id' => (string) ($session['client_id'] ?? ''),
                'scope' => (string) ($session['scope'] ?? ''),
                'state' => (string) ($session['state'] ?? ''),
                'access_type' => 'offline',
            ], static fn (string $v): bool => $v !== '');
            $retryHref = $request->path() . ($retryQuery !== [] ? ('?' . http_build_query($retryQuery)) : '');

            return $this->renderVitaMessage(
                '二维码已过期',
                '配对二维码已超时，请重新发起登录或点击下方按钮重试。',
                200,
                '<p><a class="btn btn-primary" href="' . $this->e($retryHref) . '">重新生成二维码</a></p>'
            );
        }

        if ($session['status'] === 'approved' && !empty($session['auth_code'])) {
            return $this->deliverAuthCode($session);
        }

        if ($session['status'] === 'consumed') {
            return $this->renderVitaMessage(
                '已完成授权',
                '此配对码已被使用，请返回 PS Vita 日历等待同步。'
            );
        }

        return $this->renderVitaQrPage($request->path(), $session);
    }

    /**
     * Lightweight JSON polling endpoint for PS Vita browser ES5 XMLHttpRequest.
     * GET /o/oauth2/status?pairing_token=...
     */
    public function pairingStatus(Request $request): Response
    {
        $token = trim($request->query('pairing_token'));
        $authPath = trim($request->query('auth_path', '/o/oauth2/auth'));
        if (!in_array($authPath, ['/o/oauth2/auth', '/o/oauth2/v2/auth'], true)) {
            $authPath = '/o/oauth2/auth';
        }

        if ($token === '') {
            return Response::json(['status' => 'not_found', 'label' => '未找到会话'], 404);
        }

        $session = $this->findPairingByToken($token);
        if ($session === null) {
            return Response::json(['status' => 'not_found', 'label' => '未找到会话'], 404);
        }

        $status = (string) $session['status'];
        if ($status !== 'approved' && $status !== 'consumed' && $this->isExpired((string) $session['expires_at'])) {
            $this->markPairingExpired((int) $session['id']);
            $status = 'expired';
        }

        $meta = $this->statusMeta($status);
        $redirectUrl = $status === 'approved'
            ? ($authPath . '?pairing_token=' . rawurlencode($token))
            : null;

        return Response::json([
            'status' => $status,
            'label' => $meta['label'],
            'description' => $meta['description'],
            'redirect_url' => $redirectUrl,
        ]);
    }

    public function qrImage(Request $request): Response
    {
        $token = trim($request->query('token'));
        if ($token === '' || !preg_match('/^[a-f0-9]{32,64}$/', $token)) {
            return new Response(400, 'Invalid token', ['Content-Type' => 'text/plain']);
        }

        $pairUrl = rtrim($this->config->get('APP_URL', 'https://vitacal.tqhyg.net'), '/') . '/pair/' . $token;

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
        $params = $this->extractTokenParams($request);
        $grantType = trim((string) ($params['grant_type'] ?? ''));

        return match ($grantType) {
            'authorization_code' => $this->handleAuthCodeGrant($params),
            'refresh_token' => $this->handleRefreshTokenGrant($params),
            default => Response::json([
                'error' => 'unsupported_grant_type',
                'error_description' => 'Unsupported grant_type: ' . $grantType,
            ], 400, ['Pragma' => 'no-cache']),
        };
    }

    public function userinfo(Request $request): Response
    {
        $accessToken = $request->bearerToken();
        if ($accessToken === null) {
            return Response::googleError(401, 'Missing access token.', 'authError');
        }

        $user = $this->findUserByAccessToken($accessToken);
        if ($user === null) {
            return Response::googleError(401, 'Invalid credentials.', 'authError');
        }

        $email = $this->resolveUserEmail($user);
        $displayName = (string) ($user['display_name'] ?: $user['github_login']);

        return Response::json([
            'id' => (string) $user['id'],
            'sub' => (string) $user['id'],
            'email' => $email,
            'verified_email' => true,
            'email_verified' => true,
            'name' => $displayName,
        ]);
    }

    /**
     * Google OAuth 2.0 tokeninfo endpoint (/oauth2/v1..v3/tokeninfo, /tokeninfo).
     */
    public function tokeninfo(Request $request): Response
    {
        $params = $this->extractTokenParams($request);
        $accessToken = trim((string) ($params['access_token'] ?? ''));
        $idToken = trim((string) ($params['id_token'] ?? ''));

        if ($accessToken === '' && $idToken === '') {
            $bearer = $request->bearerToken();
            if ($bearer !== null) {
                $accessToken = $bearer;
            }
        }

        if ($accessToken !== '') {
            $row = $this->db->createQueryBuilder()
                ->select('t.client_id', 't.scope', 't.expires_at', 'u.id', 'u.github_login', 'u.email', 'u.display_name')
                ->from('oauth_tokens', 't')
                ->innerJoin('t', 'users', 'u', 'u.id = t.user_id')
                ->where('t.access_token = :tok')
                ->andWhere('t.revoked = :revoked')
                ->setParameter('tok', $accessToken)
                ->setParameter('revoked', 0)
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            if (!is_array($row)) {
                return Response::json([
                    'error' => 'invalid_token',
                    'error_description' => 'Invalid Value',
                ], 400);
            }

            $expTs = strtotime((string) $row['expires_at']);
            $remaining = $expTs !== false ? max(0, $expTs - time()) : 0;
            if ($remaining <= 0) {
                return Response::json([
                    'error' => 'invalid_token',
                    'error_description' => 'Token expired',
                ], 400);
            }

            $clientId = (string) ($row['client_id'] ?? '');
            $email = $this->resolveUserEmail($row);

            return Response::json([
                'issued_to' => $clientId,
                'audience' => $clientId,
                'aud' => $clientId,
                'azp' => $clientId,
                'user_id' => (string) $row['id'],
                'sub' => (string) $row['id'],
                'scope' => $this->normalizeScope((string) ($row['scope'] ?? '')),
                'expires_in' => $remaining,
                'exp' => (string) ($expTs !== false ? $expTs : (time() + $remaining)),
                'email' => $email,
                'verified_email' => true,
                'email_verified' => 'true',
                'access_type' => 'offline',
            ]);
        }

        if ($idToken !== '') {
            $claims = $this->decodeIdTokenClaims($idToken);
            if ($claims === null) {
                return Response::json([
                    'error' => 'invalid_token',
                    'error_description' => 'Invalid id_token',
                ], 400);
            }
            return Response::json($claims);
        }

        return Response::json([
            'error' => 'invalid_request',
            'error_description' => 'Either access_token or id_token is required.',
        ], 400);
    }

    /**
     * Google OAuth 2.0 token revocation endpoint (/o/oauth2/revoke, /revoke).
     */
    public function revoke(Request $request): Response
    {
        $params = $this->extractTokenParams($request);
        $token = trim((string) ($params['token'] ?? ''));

        if ($token === '') {
            return Response::json([
                'error' => 'invalid_request',
                'error_description' => 'Missing token parameter.',
            ], 400);
        }

        $qb = $this->db->createQueryBuilder();
        $qb->update('oauth_tokens')
            ->set('revoked', ':revoked')
            ->set('updated_at', ':now')
            ->where(
                $qb->expr()->or(
                    $qb->expr()->eq('access_token', ':tok1'),
                    $qb->expr()->eq('refresh_token', ':tok2')
                )
            )
            ->andWhere('revoked = :active')
            ->setParameter('revoked', 1)
            ->setParameter('now', Database::nowUtc())
            ->setParameter('tok1', $token)
            ->setParameter('tok2', $token)
            ->setParameter('active', 0)
            ->executeStatement();

        return Response::json([], 200);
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

        $this->db->insert('pairing_sessions', [
            'pairing_token' => $pairingToken,
            'user_code' => $userCode,
            'client_id' => $request->query('client_id') ?: null,
            'redirect_uri' => $request->query('redirect_uri') ?: null,
            'scope' => $request->query('scope') ?: null,
            'state' => $request->query('state') ?: null,
            'status' => 'pending',
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findPairingByToken($pairingToken) ?? [
            'id' => (int) $this->db->lastInsertId(),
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
     * Pseudo-Bootstrap simplified layout (left QR, right 3-state status + manual refresh)
     * with pure ES5 XMLHttpRequest polling for PS Vita's legacy WebKit browser.
     *
     * @param array<string, mixed> $session
     */
    private function renderVitaQrPage(string $authPath, array $session): Response
    {
        $token = (string) $session['pairing_token'];
        $userCode = (string) $session['user_code'];
        $status = (string) ($session['status'] ?? 'pending');
        $meta = $this->statusMeta($status);

        $qrImgUrl = '/o/oauth2/qr?token=' . rawurlencode($token);
        $statusApiUrl = '/o/oauth2/status?pairing_token=' . rawurlencode($token)
            . '&auth_path=' . rawurlencode($authPath);
        $pairUrl = rtrim($this->config->get('APP_URL', 'https://vitacal.tqhyg.net'), '/') . '/pair/' . $token;

        $pendingCls = $status === 'pending' ? 'step step-active' : 'step';
        $scannedCls = $status === 'scanned' ? 'step step-active' : 'step';
        $approvedCls = $status === 'approved' ? 'step step-active' : 'step';

        $jsTokenUrl = json_encode($statusApiUrl, JSON_UNESCAPED_SLASHES) ?: '""';

        $html = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
            . '<html><head>'
            . '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>PSVCal 扫码授权</title>'
            . '<style type="text/css">'
            . $this->pseudoBootstrapCss()
            . '</style></head><body>'
            . '<div class="navbar"><div class="container"><span class="navbar-brand">PSVCal</span>'
            . '<span class="navbar-sub">PS Vita 日历授权配对</span></div></div>'
            . '<div class="container">'
            . '<div class="card">'
            . '<div class="card-header">扫码登录与设备配对</div>'
            . '<div class="card-body">'
            . '<table class="layout-table" cellpadding="0" cellspacing="0"><tr>'
            // Left column: QR code + confirmation code
            . '<td class="col-qr" valign="top">'
            . '<div class="qr-frame">'
            . '<img src="' . $this->e($qrImgUrl) . '" width="188" height="188" alt="配对二维码">'
            . '</div>'
            . '<div class="code-label">配对确认码</div>'
            . '<div class="code-pill">' . $this->e($userCode) . '</div>'
            . '</td>'
            // Right column: QR status (未扫码 / 已扫码 / 已授权) + manual refresh button
            . '<td class="col-status" valign="top">'
            . '<div class="status-title">当前二维码状态</div>'
            . '<div class="status-badge-wrap">'
            . '<span id="qr-status-badge" class="badge ' . $this->e($meta['badge_class']) . '">' . $this->e($meta['label']) . '</span>'
            . '</div>'
            . '<p id="qr-status-desc" class="status-desc">' . $this->e($meta['description']) . '</p>'
            . '<div class="step-list">'
            . '<span id="step-pending" class="' . $pendingCls . '">1. 未扫码</span>'
            . '<span class="step-arrow">&gt;</span>'
            . '<span id="step-scanned" class="' . $scannedCls . '">2. 已扫码</span>'
            . '<span class="step-arrow">&gt;</span>'
            . '<span id="step-approved" class="' . $approvedCls . '">3. 已授权</span>'
            . '</div>'
            . '<div class="action-bar">'
            . '<form method="GET" action="' . $this->e($authPath) . '" style="display:inline;margin:0;">'
            . '<input type="hidden" name="pairing_token" value="' . $this->e($token) . '">'
            . '<input type="submit" id="btn-manual-refresh" class="btn btn-primary" value="手动刷新状态">'
            . '</form>'
            . '</div>'
            . '<p id="qr-last-check" class="text-muted small">自动轮询状态中…</p>'
            . '<p class="text-muted small url-text">配对链接：' . $this->e($pairUrl) . '</p>'
            . '</td>'
            . '</tr></table>'
            . '</div>'
            . '</div>'
            . '</div>'
            // Strictly ES5 JavaScript (XMLHttpRequest + setInterval) for legacy PS Vita WebKit
            . '<script type="text/javascript">' . "\n"
            . '(function(){'
            . 'var apiUrl=' . $jsTokenUrl . ';'
            . 'var timer=null;'
            . 'var badgeEl=document.getElementById("qr-status-badge");'
            . 'var descEl=document.getElementById("qr-status-desc");'
            . 'var checkEl=document.getElementById("qr-last-check");'
            . 'var stepPending=document.getElementById("step-pending");'
            . 'var stepScanned=document.getElementById("step-scanned");'
            . 'var stepApproved=document.getElementById("step-approved");'
            . 'function setSteps(st){'
            . '  if(stepPending){stepPending.className=(st==="pending")?"step step-active":"step";}'
            . '  if(stepScanned){stepScanned.className=(st==="scanned")?"step step-active":"step";}'
            . '  if(stepApproved){stepApproved.className=(st==="approved"||st==="consumed")?"step step-active":"step";}'
            . '}'
            . 'function applyState(st,label,desc){'
            . '  var cls="badge badge-secondary";'
            . '  if(st==="scanned"){cls="badge badge-warning";}'
            . '  else if(st==="approved"||st==="consumed"){cls="badge badge-success";}'
            . '  else if(st==="expired"||st==="not_found"){cls="badge badge-danger";}'
            . '  if(badgeEl){badgeEl.className=cls;badgeEl.innerHTML=label;}'
            . '  if(descEl&&desc){descEl.innerHTML=desc;}'
            . '  setSteps(st);'
            . '}'
            . 'function nowText(){'
            . '  var d=new Date();'
            . '  var hh=(d.getHours()<10?"0":"")+d.getHours();'
            . '  var mm=(d.getMinutes()<10?"0":"")+d.getMinutes();'
            . '  var ss=(d.getSeconds()<10?"0":"")+d.getSeconds();'
            . '  return hh+":"+mm+":"+ss;'
            . '}'
            . 'function poll(){'
            . '  var xhr;'
            . '  try{xhr=new XMLHttpRequest();}catch(e){return;}'
            . '  xhr.open("GET",apiUrl+"&_="+(new Date().getTime()),true);'
            . '  xhr.onreadystatechange=function(){'
            . '    if(xhr.readyState!==4){return;}'
            . '    if(xhr.status!==200){'
            . '      if(checkEl){checkEl.innerHTML="状态检测失败，请点击「手动刷新状态」重试 ("+nowText()+")";}'
            . '      return;'
            . '    }'
            . '    var data;'
            . '    try{data=JSON.parse(xhr.responseText);}catch(err){return;}'
            . '    if(!data||!data.status){return;}'
            . '    applyState(data.status,data.label||data.status,data.description||"");'
            . '    if(checkEl){checkEl.innerHTML="上次检测："+nowText();}'
            . '    if(data.status==="approved"&&data.redirect_url){'
            . '      if(timer){clearInterval(timer);timer=null;}'
            . '      window.location.href=data.redirect_url;'
            . '    }else if(data.status==="expired"||data.status==="consumed"||data.status==="not_found"){'
            . '      if(timer){clearInterval(timer);timer=null;}'
            . '    }'
            . '  };'
            . '  xhr.send(null);'
            . '}'
            . 'timer=setInterval(poll,2000);'
            . 'poll();'
            . '})();'
            . '</script>'
            . '</body></html>';

        return Response::html($html);
    }

    /**
     * @return array{label: string, description: string, badge_class: string}
     */
    private function statusMeta(string $status): array
    {
        return match ($status) {
            'scanned' => [
                'label' => '已扫码',
                'description' => '手机已扫描二维码，请在手机浏览器完成 GitHub 登录并点击「确认绑定」。',
                'badge_class' => 'badge-warning',
            ],
            'approved' => [
                'label' => '已授权',
                'description' => '手机端已确认授权，正在自动返回 PS Vita 日历应用…',
                'badge_class' => 'badge-success',
            ],
            'consumed' => [
                'label' => '已授权',
                'description' => '授权流程已完成，请返回 PS Vita 日历应用。',
                'badge_class' => 'badge-success',
            ],
            'expired' => [
                'label' => '已过期',
                'description' => '二维码已超时失效，请点击「手动刷新状态」或重新发起登录。',
                'badge_class' => 'badge-danger',
            ],
            default => [
                'label' => '未扫码',
                'description' => '请使用手机扫描左侧二维码，绑定您的 PSVCal 日历账号。',
                'badge_class' => 'badge-secondary',
            ],
        };
    }

    /**
     * Simplified CSS matching Bootstrap 5 light theme colors without flexbox/grid/CSS variables.
     */
    private function pseudoBootstrapCss(): string
    {
        return 'body{margin:0;padding:0;background:#f8f9fa;color:#212529;font-family:sans-serif;font-size:14px;line-height:1.5;}'
            . '.navbar{background:#000000;color:#ffffff;padding:10px 0;margin-bottom:16px;border-bottom:1px solid #222222;}'
            . '.navbar-brand{font-size:18px;font-weight:bold;color:#ffffff;margin-right:10px;}'
            . '.navbar-sub{font-size:13px;color:#adb5bd;}'
            . '.container{width:92%;max-width:760px;margin:0 auto;}'
            . '.card{background:#ffffff;border:1px solid #dee2e6;border-radius:6px;}'
            . '.card-header{background:#f1f5f9;border-bottom:1px solid #dee2e6;padding:10px 16px;font-weight:bold;font-size:15px;color:#212529;}'
            . '.card-body{padding:16px;}'
            . '.layout-table{width:100%;border-collapse:collapse;}'
            . '.col-qr{width:230px;text-align:center;padding-right:18px;border-right:1px solid #e9ecef;}'
            . '.col-status{padding-left:20px;text-align:left;}'
            . '.qr-frame{display:inline-block;padding:8px;background:#ffffff;border:1px solid #ced4da;border-radius:6px;}'
            . '.code-label{font-size:12px;color:#6c757d;margin-top:8px;}'
            . '.code-pill{display:inline-block;margin-top:4px;padding:4px 12px;background:#e9ecef;border-radius:4px;font-family:monospace;font-size:16px;font-weight:bold;letter-spacing:1px;color:#212529;}'
            . '.status-title{font-size:13px;color:#6c757d;margin-bottom:6px;}'
            . '.status-badge-wrap{margin-bottom:10px;}'
            . '.badge{display:inline-block;padding:6px 14px;font-size:15px;font-weight:bold;border-radius:4px;color:#ffffff;}'
            . '.badge-secondary{background:#6c757d;}'
            . '.badge-warning{background:#ffc107;color:#212529;}'
            . '.badge-success{background:#198754;}'
            . '.badge-danger{background:#dc3545;}'
            . '.status-desc{margin:0 0 12px 0;font-size:14px;color:#212529;}'
            . '.step-list{margin:0 0 14px 0;padding:8px 10px;background:#f8f9fa;border:1px solid #e9ecef;border-radius:4px;font-size:12px;}'
            . '.step{display:inline-block;padding:2px 6px;border-radius:3px;color:#6c757d;}'
            . '.step-active{background:#0d6efd;color:#ffffff;font-weight:bold;}'
            . '.step-arrow{color:#adb5bd;margin:0 4px;}'
            . '.action-bar{margin:12px 0 10px 0;}'
            . '.btn{display:inline-block;padding:8px 16px;font-size:14px;font-weight:bold;text-decoration:none;border:1px solid transparent;border-radius:4px;cursor:pointer;}'
            . '.btn-primary{background:#0d6efd;border-color:#0d6efd;color:#ffffff;}'
            . '.text-muted{color:#6c757d;}'
            . '.small{font-size:12px;margin:4px 0;}'
            . '.url-text{word-break:break-all;}';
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

        if ($redirectUri === '' || str_starts_with(strtolower($redirectUri), 'urn:ietf:wg:oauth:2.0:oob')) {
            $html = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
                . '<html><head>'
                . '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
                . '<title>Success code=' . $this->e($code) . '</title>'
                . '<style type="text/css">' . $this->pseudoBootstrapCss()
                . '.code-input{width:90%;max-width:460px;padding:8px;font-size:15px;border:1px solid #ced4da;border-radius:4px;text-align:center;}</style>'
                . '</head><body>'
                . '<div class="navbar"><div class="container"><span class="navbar-brand">PSVCal</span></div></div>'
                . '<div class="container"><div class="card"><div class="card-header">已授权 / Authorization Successful</div>'
                . '<div class="card-body" style="text-align:center;">'
                . '<p><span class="badge badge-success">已授权</span></p>'
                . '<p>如果日历应用未自动关闭此页面，请复制以下授权码：</p>'
                . '<p><input class="code-input" type="text" readonly="readonly" value="' . $this->e($code) . '"></p>'
                . '</div></div></div></body></html>';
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
            . '<title>Redirecting...</title>'
            . '<style type="text/css">' . $this->pseudoBootstrapCss() . '</style></head><body>'
            . '<div class="navbar"><div class="container"><span class="navbar-brand">PSVCal</span></div></div>'
            . '<div class="container"><div class="card"><div class="card-body" style="text-align:center;">'
            . '<p><span class="badge badge-success">已授权</span></p>'
            . '<p>配对成功，正在返回日历应用…</p>'
            . '<p><a class="btn btn-primary" href="' . $this->e($target) . '">点击此处继续</a></p>'
            . '</div></div></div></body></html>';

        return Response::redirect($target, 302, $fallbackHtml);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function handleAuthCodeGrant(array $params): Response
    {
        $code = trim((string) ($params['code'] ?? ''));
        if ($code === '') {
            return Response::json([
                'error' => 'invalid_request',
                'error_description' => 'Missing authorization code.',
            ], 400, ['Pragma' => 'no-cache']);
        }

        $session = $this->findPairingByAuthCode($code);
        if ($session === null && str_contains($code, '%')) {
            $decodedCode = rawurldecode($code);
            if ($decodedCode !== $code) {
                $session = $this->findPairingByAuthCode($decodedCode);
            }
        }

        if ($session === null || $session['status'] !== 'approved' || empty($session['user_id'])) {
            return Response::json([
                'error' => 'invalid_grant',
                'error_description' => 'Invalid or already used authorization code.',
            ], 400, ['Pragma' => 'no-cache']);
        }

        if ($this->isExpired((string) $session['expires_at'])) {
            $this->markPairingExpired((int) $session['id']);
            return Response::json([
                'error' => 'invalid_grant',
                'error_description' => 'Authorization code expired.',
            ], 400, ['Pragma' => 'no-cache']);
        }

        $now = Database::nowUtc();
        $ttl = max(300, $this->config->getInt('ACCESS_TOKEN_TTL_SECONDS', 3600));
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl);
        $accessToken = 'ya29.psvcal_' . bin2hex(random_bytes(24));
        $refreshToken = '1//psvcal_' . bin2hex(random_bytes(24));
        $rawScope = (string) ($session['scope'] ?? 'https://www.googleapis.com/auth/calendar');
        $normalizedScope = $this->normalizeScope($rawScope);
        $clientId = (string) ($session['client_id'] ?? ($params['client_id'] ?? ''));

        $this->db->transactional(
            static function (Connection $db) use ($session, $clientId, $accessToken, $refreshToken, $normalizedScope, $expiresAt, $now): void {
                $db->update('pairing_sessions', [
                    'status' => 'consumed',
                    'updated_at' => $now,
                ], [
                    'id' => (int) $session['id'],
                ]);

                $db->insert('oauth_tokens', [
                    'user_id' => (int) $session['user_id'],
                    'client_id' => $clientId !== '' ? $clientId : null,
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'scope' => $normalizedScope,
                    'expires_at' => $expiresAt,
                    'revoked' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        );

        $payload = [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'refresh_token' => $refreshToken,
            'scope' => $normalizedScope,
        ];

        if ($this->scopeNeedsIdToken($normalizedScope)) {
            $user = $this->findUserById((int) $session['user_id']);
            if ($user !== null) {
                $payload['id_token'] = $this->buildIdToken($user, $clientId, $accessToken, $ttl);
            }
        }

        return Response::json($payload, 200, ['Pragma' => 'no-cache']);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function handleRefreshTokenGrant(array $params): Response
    {
        $refreshToken = trim((string) ($params['refresh_token'] ?? ''));
        if ($refreshToken === '') {
            return Response::json([
                'error' => 'invalid_request',
                'error_description' => 'Missing refresh_token.',
            ], 400, ['Pragma' => 'no-cache']);
        }

        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('oauth_tokens')
            ->where('refresh_token = :rt')
            ->andWhere('revoked = :revoked')
            ->setParameter('rt', $refreshToken)
            ->setParameter('revoked', 0)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        if (!is_array($row)) {
            return Response::json([
                'error' => 'invalid_grant',
                'error_description' => 'Refresh token is invalid or revoked.',
            ], 400, ['Pragma' => 'no-cache']);
        }

        $ttl = max(300, $this->config->getInt('ACCESS_TOKEN_TTL_SECONDS', 3600));
        $now = Database::nowUtc();
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl);
        $newAccessToken = 'ya29.psvcal_' . bin2hex(random_bytes(24));
        $normalizedScope = $this->normalizeScope((string) ($row['scope'] ?? 'https://www.googleapis.com/auth/calendar'));

        $this->db->update('oauth_tokens', [
            'access_token' => $newAccessToken,
            'expires_at' => $expiresAt,
            'updated_at' => $now,
        ], [
            'id' => (int) $row['id'],
        ]);

        $payload = [
            'access_token' => $newAccessToken,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'scope' => $normalizedScope,
        ];

        if ($this->scopeNeedsIdToken($normalizedScope)) {
            $user = $this->findUserById((int) $row['user_id']);
            if ($user !== null) {
                $payload['id_token'] = $this->buildIdToken(
                    $user,
                    (string) ($row['client_id'] ?? ''),
                    $newAccessToken,
                    $ttl
                );
            }
        }

        return Response::json($payload, 200, ['Pragma' => 'no-cache']);
    }

    /**
     * Extracts OAuth parameters from form body, raw form fallback, JSON body, or query string.
     *
     * @return array<string, mixed>
     */
    private function extractTokenParams(Request $request): array
    {
        $params = $request->queryParams();

        $raw = trim($request->rawBody());
        if ($raw !== '' && !str_starts_with($raw, '{') && !str_starts_with($raw, '[') && str_contains($raw, '=')) {
            parse_str($raw, $parsedRaw);
            if (is_array($parsedRaw)) {
                $params = array_merge($params, $parsedRaw);
            }
        }

        $json = $request->jsonBody();
        if (is_array($json)) {
            $params = array_merge($params, $json);
        }

        $post = $request->postParams();
        if ($post !== []) {
            $params = array_merge($params, $post);
        }

        return $params;
    }

    /**
     * Expands short Google OAuth2 scopes (e.g. "email") to canonical Google scope strings.
     */
    private function normalizeScope(string $rawScope): string
    {
        $tokens = preg_split('/\s+/', trim($rawScope)) ?: [];
        $out = [];
        $hasIdentity = false;

        foreach ($tokens as $tok) {
            if ($tok === '') {
                continue;
            }
            if ($tok === 'email') {
                $tok = 'https://www.googleapis.com/auth/userinfo.email';
                $hasIdentity = true;
            } elseif ($tok === 'profile') {
                $tok = 'https://www.googleapis.com/auth/userinfo.profile';
                $hasIdentity = true;
            } elseif (
                $tok === 'openid'
                || $tok === 'https://www.googleapis.com/auth/userinfo.email'
                || $tok === 'https://www.googleapis.com/auth/userinfo.profile'
            ) {
                $hasIdentity = true;
            }
            if (!in_array($tok, $out, true)) {
                $out[] = $tok;
            }
        }

        if ($out === []) {
            $out[] = 'https://www.googleapis.com/auth/calendar';
        }
        if ($hasIdentity && !in_array('openid', $out, true)) {
            $out[] = 'openid';
        }

        return implode(' ', $out);
    }

    private function scopeNeedsIdToken(string $scope): bool
    {
        $tokens = preg_split('/\s+/', trim($scope)) ?: [];
        foreach ($tokens as $tok) {
            if (in_array($tok, [
                'openid',
                'email',
                'profile',
                'https://www.googleapis.com/auth/userinfo.email',
                'https://www.googleapis.com/auth/userinfo.profile',
            ], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Builds a Google-compatible OIDC ID Token JWT containing email and identity claims.
     *
     * @param array<string, mixed> $user
     */
    private function buildIdToken(array $user, string $clientId, string $accessToken, int $ttl): string
    {
        $now = time();
        $atHashBytes = substr(hash('sha256', $accessToken, true), 0, 16);
        $header = [
            'alg' => 'HS256',
            'typ' => 'JWT',
        ];
        $claims = [
            'iss' => 'https://accounts.google.com',
            'azp' => $clientId,
            'aud' => $clientId,
            'sub' => (string) $user['id'],
            'email' => $this->resolveUserEmail($user),
            'email_verified' => true,
            'at_hash' => $this->base64UrlEncode($atHashBytes),
            'iat' => $now,
            'exp' => $now + $ttl,
        ];

        $h64 = $this->base64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES) ?: '{}');
        $p64 = $this->base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES) ?: '{}');
        $signingInput = $h64 . '.' . $p64;
        $secret = $this->config->get('APP_ENC_KEY', 'vitacal-default-jwt-key');
        $sig = hash_hmac('sha256', $signingInput, $secret, true);

        return $signingInput . '.' . $this->base64UrlEncode($sig);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeIdTokenClaims(string $idToken): ?array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }
        $secret = $this->config->get('APP_ENC_KEY', 'vitacal-default-jwt-key');
        $expected = $this->base64UrlEncode(hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true));
        if (!hash_equals($expected, $parts[2])) {
            return null;
        }
        $payloadJson = $this->base64UrlDecode($parts[1]);
        if ($payloadJson === null) {
            return null;
        }
        $claims = json_decode($payloadJson, true);
        return is_array($claims) ? $claims : null;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): ?string
    {
        $padded = strtr($data, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, true);
        return $decoded === false ? null : $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUserById(int $userId): ?array
    {
        $row = $this->db->createQueryBuilder()
            ->select('id', 'github_login', 'email', 'display_name')
            ->from('users')
            ->where('id = :id')
            ->setParameter('id', $userId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUserByAccessToken(string $accessToken): ?array
    {
        $row = $this->db->createQueryBuilder()
            ->select('u.id', 'u.github_login', 'u.email', 'u.display_name')
            ->from('oauth_tokens', 't')
            ->innerJoin('t', 'users', 'u', 'u.id = t.user_id')
            ->where('t.access_token = :tok')
            ->andWhere('t.revoked = :revoked')
            ->setParameter('tok', $accessToken)
            ->setParameter('revoked', 0)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function resolveUserEmail(array $user): string
    {
        if (!empty($user['email'])) {
            return (string) $user['email'];
        }
        $appHost = parse_url($this->config->get('APP_URL', 'https://vitacal.tqhyg.net'), PHP_URL_HOST);
        $domain = is_string($appHost) && $appHost !== '' ? $appHost : 'vitacal.tqhyg.net';
        return (string) $user['github_login'] . '@users.' . $domain;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPairingByAuthCode(string $code): ?array
    {
        $row = $this->db->createQueryBuilder()
            ->select('*')
            ->from('pairing_sessions')
            ->where('auth_code = :code')
            ->setParameter('code', $code)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPairingByToken(string $token): ?array
    {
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

    private function renderVitaMessage(string $title, string $body, int $status = 200, string $extraHtml = ''): Response
    {
        $html = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
            . '<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
            . '<title>' . $this->e($title) . '</title>'
            . '<style type="text/css">' . $this->pseudoBootstrapCss() . '</style>'
            . '</head><body>'
            . '<div class="navbar"><div class="container"><span class="navbar-brand">PSVCal</span></div></div>'
            . '<div class="container"><div class="card"><div class="card-header">' . $this->e($title) . '</div>'
            . '<div class="card-body" style="text-align:center;"><p>' . $this->e($body) . '</p>' . $extraHtml . '</div>'
            . '</div></div></body></html>';
        return Response::html($html, $status);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
