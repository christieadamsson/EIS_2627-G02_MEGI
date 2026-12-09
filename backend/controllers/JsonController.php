<?php
// Controller base - what every JSON endpoint needs: check the HTTP method, read the JSON body,
// answer {success, ...} and turn AuthException into {success: false, error[, field]} with its HTTP code.
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/AuthService.php';

abstract class JsonController
{
    protected function jsonBody(): array
    {
        $data = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($data)) {
            throw new AuthException('Send the form as JSON.', 400);
        }
        return $data;
    }

    protected function requireMethod(string $method): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== $method) {
            header('Allow: ' . $method);
            $this->respond(405, ['success' => false, 'error' => 'Use ' . $method]);
        }
    }

    protected function handle(callable $work): never
    {
        try {
            $this->respond(200, ['success' => true] + $work());
        } catch (AuthException $e) {
            $body = ['success' => false, 'error' => $e->getMessage()];
            if ($e->getField() !== null) {
                $body['field'] = $e->getField();
            }
            $this->respond($e->getHttpCode(), $body);
        } catch (Throwable $e) {
            error_log(static::class . ': ' . $e->getMessage());
            $this->respond(500, ['success' => false, 'error' => 'Internal error']);
        }
    }

    protected function respond(int $code, array $body): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body);
        exit;
    }
}
