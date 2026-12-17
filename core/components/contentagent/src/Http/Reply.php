<?php

namespace ContentAgent\Http;

/** HTTP-Antwort der Endpunkte, mit JSON als Inhalt. */
final class Reply
{
    /** @param array|null $body null: Antwort ohne Inhalt */
    public function __construct(public readonly int $status, public readonly ?array $body = null, public readonly array $headers = [])
    {
    }

    /** Fehler im Format von JSON-RPC, für den MCP-Endpunkt */
    public static function error(int $status, int $code, string $message, string|int|null $id = null, ?array $data = null, array $headers = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return new self($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], $headers);
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->body !== null) {
            header('Content-Type: application/json');
            echo json_encode($this->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
    }
}
