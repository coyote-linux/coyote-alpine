<?php

namespace Coyote\WebAdmin\Api;

/**
 * Base API controller with common functionality.
 */
abstract class BaseApi
{
    /**
     * Send a JSON response.
     *
     * @param array $data Response data
     * @param int $code HTTP status code
     * @return void
     */
    protected function json(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode($data, JSON_PRETTY_PRINT);
    }

    /**
     * Send an error response.
     *
     * @param string $message Error message
     * @param int $code HTTP status code
     * @return void
     */
    protected function error(string $message, int $code = 400): void
    {
        $this->json(['error' => $message], $code);
    }

    /**
     * Send a success response.
     *
     * @param string $message Success message
     * @param array $data Additional data
     * @return void
     */
    protected function success(string $message, array $data = []): void
    {
        $this->json(array_merge(['success' => true, 'message' => $message], $data));
    }

    /** Decode objects separately from arrays, including empty lists and numeric keys. */
    protected function getJsonBody(bool $optional = false): ?array
    {
        $body = file_get_contents('php://input', false, null, 0, 4097);
        if ($optional && $body === '' && empty($_SERVER['CONTENT_LENGTH'])) {
            return [];
        }
        $type = explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0];
        if (strtolower(trim($type)) !== 'application/json') {
            $this->error('Expected application/json', 415);
            return null;
        }
        if ($body === false || strlen($body) > 4096) {
            $this->error('Invalid request size', 413);
            return null;
        }
        $object = json_decode($body, false, 6);
        if (!$object instanceof \stdClass) {
            $this->error('Expected a JSON object');
            return null;
        }
        return (array)$object;
    }
}
