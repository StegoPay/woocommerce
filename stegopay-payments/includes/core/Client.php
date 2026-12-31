<?php
/**
 * The StegoPay API, as this plugin uses it. Keys stay on the server: nothing here reaches the browser.
 */

namespace StegoPay\Woo;

class ApiError extends \RuntimeException
{
    /** @var int */
    public $status;

    public function __construct(string $message, int $status = 0)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

class Client
{
    /** @var string */
    private $base;
    /** @var string */
    private $key;
    /** @var callable|null  fn(string $method, string $url, array $headers, ?string $body): array [status, body] */
    private $transport;

    public function __construct(string $base, string $key, ?callable $transport = null)
    {
        $this->base = rtrim($base, '/');
        $this->key = $key;
        $this->transport = $transport;
    }

    public function createPayment(array $body): array
    {
        return $this->call('POST', '/v1/payments', $body);
    }

    public function getPayment(string $paymentId): array
    {
        if (!preg_match('/^pay_[A-Za-z0-9_-]{1,36}$/', $paymentId)) {
            throw new ApiError("bad payment id");
        }
        return $this->call('GET', '/v1/payments/' . $paymentId);
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        if ($this->key === '') {
            throw new ApiError("no StegoPay API key set for this mode");
        }
        $headers = ['Authorization: Bearer ' . $this->key, 'Content-Type: application/json', 'Accept: application/json',
                    'User-Agent: stegopay-woocommerce/' . Logic::VERSION];
        $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES);
        list($status, $raw) = $this->transport
            ? call_user_func($this->transport, $method, $this->base . $path, $headers, $json)
            : $this->curl($method, $this->base . $path, $headers, $json);
        $data = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            $msg = is_array($data) ? (string) ($data['error'] ?? $data['detail'] ?? 'error') : 'no answer';
            throw new ApiError("StegoPay answered HTTP $status: " . substr($msg, 0, 300), (int) $status);
        }
        return $data;
    }

    private function curl(string $method, string $url, array $headers, $json): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            throw new ApiError("couldn't reach StegoPay: " . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, $raw];
    }
}
