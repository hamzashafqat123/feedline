<?php

declare(strict_types=1);

namespace App\Http;

use App\Feed\Refusal;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Turns every exception into problem details: { type, title, status, detail }. */
final class Problem
{
    public static function from(Throwable $e): JsonResponse
    {
        if ($e instanceof Refusal) {
            return self::response('urn:feedline:'.$e->reason, $e->reason === 'self-follow' ? 422 : 404, $e->getMessage());
        }
        if ($e instanceof ValidationException) {
            return self::response('urn:feedline:invalid-request', 422, $e->getMessage(), ['errors' => $e->errors()]);
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return self::response('about:blank', $status, $e->getMessage() ?: (Response::$statusTexts[$status] ?? 'Error'), headers: $e->getHeaders());
        }
        if ($e instanceof PDOException && self::isTemporary($e)) {
            return self::response('urn:feedline:database-busy', 503, 'The database did not answer in time. Try again.', headers: ['Retry-After' => '1']);
        }

        return self::response('about:blank', 500, config('app.debug') ? $e->getMessage() : 'Something went wrong.');
    }

    /** Lock timeouts, deadlocks, restarts and lost connections. Never a broken constraint: that is a bug. */
    private static function isTemporary(PDOException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array(substr($state, 0, 2), ['08', '40', '53', '57'], true)
            || in_array($state, ['55P03', '25P03'], true)
            || (new LostConnectionDetector)->causedByLostConnection($e);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    private static function response(string $type, int $status, string $detail, array $extra = [], array $headers = []): JsonResponse
    {
        return new JsonResponse(
            ['type' => $type, 'title' => Response::$statusTexts[$status] ?? 'Error', 'status' => $status, 'detail' => $detail, ...$extra],
            $status,
            [...$headers, 'Content-Type' => 'application/problem+json'],
        );
    }
}
