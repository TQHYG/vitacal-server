<?php

declare(strict_types=1);

namespace PsvCal\Controller;

use GuzzleHttp\Client;
use PDO;
use PsvCal\Config;
use PsvCal\Database;
use PsvCal\Http\Request;
use PsvCal\Http\Response;

/**
 * GitHub OAuth 2.0 authentication for the phone/desktop management WebUI.
 */
final class GitHubAuthController
{
    public function __construct(
        private Config $config,
        private PDO $pdo
    ) {
    }

    public function redirect(Request $request): Response
    {
        $clientId = $this->config->get('GITHUB_CLIENT_ID');
        if ($clientId === '') {
            return Response::html('<h1>GitHub OAuth 未配置</h1><p>请在 .env 中配置 GITHUB_CLIENT_ID 与 GITHUB_CLIENT_SECRET。</p>', 500);
        }

        $state = bin2hex(random_bytes(16));
        $_SESSION['gh_oauth_state'] = $state;

        $next = trim($request->query('next'));
        if ($next !== '' && str_starts_with($next, '/')) {
            $_SESSION['post_login_redirect'] = $next;
        }

        $redirectUri = $this->config->get(
            'GITHUB_REDIRECT_URI',
            rtrim($this->config->get('APP_URL', 'https://vitacal.tqhyg.net'), '/') . '/auth/github/callback'
        );

        $url = 'https://github.com/login/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'read:user user:email',
            'state' => $state,
        ]);

        return Response::redirect($url);
    }

    public function callback(Request $request): Response
    {
        $state = $request->query('state');
        $expectedState = (string) ($_SESSION['gh_oauth_state'] ?? '');
        unset($_SESSION['gh_oauth_state']);

        if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
            return Response::html('<h1>Invalid OAuth state</h1><p><a href="/">返回首页</a></p>', 400);
        }

        $code = $request->query('code');
        if ($code === '') {
            return Response::html('<h1>Missing OAuth code</h1><p><a href="/">返回首页</a></p>', 400);
        }

        $http = new Client(['timeout' => 15.0, 'http_errors' => false]);
        $tokenResp = $http->post('https://github.com/login/oauth/access_token', [
            'headers' => ['Accept' => 'application/json'],
            'form_params' => [
                'client_id' => $this->config->get('GITHUB_CLIENT_ID'),
                'client_secret' => $this->config->get('GITHUB_CLIENT_SECRET'),
                'code' => $code,
            ],
        ]);

        $tokenData = json_decode((string) $tokenResp->getBody(), true);
        $accessToken = is_array($tokenData) ? (string) ($tokenData['access_token'] ?? '') : '';
        if ($accessToken === '') {
            return Response::html('<h1>GitHub 登录失败</h1><p>无法换取 access_token。</p>', 400);
        }

        $userResp = $http->get('https://api.github.com/user', [
            'headers' => [
                'Authorization' => 'Bearer ' . $accessToken,
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'PSVCal/1.0',
            ],
        ]);

        $ghUser = json_decode((string) $userResp->getBody(), true);
        if (!is_array($ghUser) || empty($ghUser['id']) || empty($ghUser['login'])) {
            return Response::html('<h1>无法读取 GitHub 用户信息</h1>', 502);
        }

        $userId = $this->upsertUser(
            (string) $ghUser['id'],
            (string) $ghUser['login'],
            isset($ghUser['email']) && is_string($ghUser['email']) ? $ghUser['email'] : null,
            isset($ghUser['name']) && is_string($ghUser['name']) ? $ghUser['name'] : null
        );

        $_SESSION['user_id'] = $userId;
        $target = (string) ($_SESSION['post_login_redirect'] ?? '/');
        unset($_SESSION['post_login_redirect']);

        return Response::redirect($target);
    }

    public function logout(Request $request): Response
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        return Response::redirect('/');
    }

    private function upsertUser(string $githubId, string $login, ?string $email, ?string $name): int
    {
        $now = Database::nowUtc();
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE github_id = :gid LIMIT 1');
        $stmt->execute([':gid' => $githubId]);
        $existing = $stmt->fetch();

        if (is_array($existing)) {
            $upd = $this->pdo->prepare(
                'UPDATE users SET github_login = :login, email = :email, display_name = :name, updated_at = :now WHERE id = :id'
            );
            $upd->execute([
                ':login' => $login,
                ':email' => $email,
                ':name' => $name,
                ':now' => $now,
                ':id' => (int) $existing['id'],
            ]);
            return (int) $existing['id'];
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO users (github_id, github_login, email, display_name, created_at, updated_at)
             VALUES (:gid, :login, :email, :name, :now, :now)'
        );
        $ins->execute([
            ':gid' => $githubId,
            ':login' => $login,
            ':email' => $email,
            ':name' => $name,
            ':now' => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
