<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use RuntimeException;

class ConverterClient
{
    public const MAX_SOURCE_BYTES = 20 * 1024 * 1024;
    public const MAX_RESULT_BYTES = 150 * 1024 * 1024;
    private const MAX_LOG_BYTES = 2 * 1024 * 1024;

    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(getenv('VESTNIK_CONVERTER_URL') ?: 'http://converter-api:8000', '/');
    }

    public function submit(string $path, string $extension, array $metadata, array $publication = []): array
    {
        $form = ['file' => new \CURLFile($path, '', "article.{$extension}")];
        if ($metadata) {
            $form['metadata'] = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if ($publication) {
            $form['publication'] = json_encode($publication, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        return $this->request('/jobs', $form);
    }

    public function status(string $id): array
    {
        return $this->request('/jobs/' . rawurlencode($id));
    }

    public function log(string $id): ?string
    {
        [$status, $body] = $this->request('/jobs/' . rawurlencode($id) . '/log', json: false);
        return $status === 200 && $body !== '' ? $body : null;
    }

    public function download(string $id, string $path): ?int
    {
        $file = fopen($path, 'wb');
        if (!$file) {
            throw new RuntimeException('Cannot open conversion result for download');
        }
        try {
            [$status] = $this->request('/jobs/' . rawurlencode($id) . '/result', null, $file);
            return $status;
        } finally {
            fclose($file);
        }
    }

    private function request(string $path, ?array $form = null, $file = null, bool $json = true): array
    {
        $curl = curl_init($this->baseUrl . $path);
        $body = '';
        $received = 0;
        $limit = $file ? self::MAX_RESULT_BYTES : ($json ? 64 * 1024 : self::MAX_LOG_BYTES);
        $tooLarge = false;
        curl_setopt_array($curl, [
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $file || $form ? 20 : 6,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($file, $limit, &$body, &$received, &$tooLarge): int {
                $received += strlen($chunk);
                if ($received > $limit) {
                    $tooLarge = true;
                    return 0;
                }
                if ($file) {
                    return (int) fwrite($file, $chunk);
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($form !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $form);
        }

        try {
            $ok = curl_exec($curl);
            if ($tooLarge) {
                throw new RuntimeException('Converter response exceeds the download limit');
            }
            return [$ok ? (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : null, $json ? json_decode($body, true) : $body];
        } finally {
            curl_close($curl);
        }
    }
}
