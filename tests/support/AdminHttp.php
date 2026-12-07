<?php

declare(strict_types=1);

final class AdminTestServer
{
    private $process;
    private string $url;
    public string $storage;

    public function __construct(string $root, string $workspace, array $settings = [], bool $serveProjectRoot = false)
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        check($listener !== false, 'Failed to allocate a local test port');
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $this->url = 'http://' . $address . ($serveProjectRoot ? '/public/index.php' : '/');
        $name = '/http-' . bin2hex(random_bytes(5));
        $this->storage = $workspace . $name;
        $env = array_merge(getenv(), [
            'SESSION_SECURE_COOKIE' => 'false',
            'APP_STORAGE_PATH' => $this->storage,
            'LOGIN_ACCOUNT_ATTEMPTS' => '50',
            'LOGIN_IP_ATTEMPTS' => '100',
        ], $settings);
        $uploads = $this->storage . '/upload-temp';
        mkdir($uploads, 0700, true);
        $this->process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'display_startup_errors=0',
            '-d', 'upload_tmp_dir=' . $uploads, '-d', 'upload_max_filesize=5M', '-d', 'post_max_size=6M',
            '-d', 'session.upload_progress.enabled=0', '-S', $address, '-t', $serveProjectRoot ? $root : $root . '/public'], [
            0 => ['pipe', 'r'],
            1 => ['file', $workspace . $name . '.log', 'a'],
            2 => ['file', $workspace . $name . '.log', 'a'],
        ], $pipes, $root, $env);
        check(is_resource($this->process), 'Could not start the test HTTP server');
        fclose($pipes[0]);
        register_shutdown_function([$this, 'close']);

        $deadline = microtime(true) + 5;
        do {
            $socket = @stream_socket_client('tcp://' . $address, $code, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline && proc_get_status($this->process)['running']);
        throw new RuntimeException('Test HTTP server did not start');
    }

    public function client(string $session = ''): AdminTestClient
    {
        return new AdminTestClient($this->url, $session);
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }
}

final class AdminTestClient
{
    private string $url;
    public string $session;

    public function __construct(string $url, string $session)
    {
        $this->url = $url;
        $this->session = $session;
    }

    public function request(string $page = '', ?array $post = null, array $query = [], array $files = [], array $requestHeaders = []): array
    {
        $query = ($page === '' ? [] : ['page' => $page]) + $query;
        $curl = curl_init($this->url . ($query === [] ? '' : '?' . http_build_query($query)));
        $headers = [];
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_COOKIE => $this->session === '' ? '' : 'reservation_admin=' . $this->session,
            CURLOPT_HEADERFUNCTION => function ($curl, string $header) use (&$headers): int {
                if (preg_match('/^Set-Cookie: reservation_admin=([^;]+);/i', $header, $parts)) {
                    $this->session = $parts[1];
                }
                $separator = strpos($header, ':');
                if ($separator !== false) {
                    $headers[strtolower(substr($header, 0, $separator))] = trim(substr($header, $separator + 1));
                }
                return strlen($header);
            },
        ]);
        if ($post !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $files === [] ? http_build_query($post) : $post + $files);
        }
        $body = curl_exec($curl);
        check(is_string($body), 'HTTP test request failed: ' . curl_error($curl));
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['status' => $status, 'body' => $body, 'headers' => $headers];
    }

    public function token(string $page): string
    {
        $response = $this->request($page);
        same(200, $response['status'], 'Request for a CSRF token');
        check(preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $response['body'], $match) === 1, 'Missing CSRF token');
        return $match[1];
    }

    public function login(string $email, string $password): array
    {
        return $this->submit('login', ['email' => $email, 'password' => $password]);
    }

    public function submit(string $page, array $fields): array
    {
        return $this->request($page, ['csrf_token' => $this->token($page)] + $fields);
    }
}
