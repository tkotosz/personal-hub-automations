<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\Domain\CallAnswer;
use App\Domain\Services;
use App\Domain\Tool;
use App\Infrastructure\Catalog\FileCatalog;
use JsonException;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The services called on the platform's network: the tool's operation POSTed to its service's
 * admin subgraph (the address from the catalog) as the owner (`Authorization: Bearer
 * <OWNER_TOKEN>`, as gateway-admin sends it, and `x-hub-client: automations`, which tells the
 * service which client acted for the owner). An answer that is not 200 JSON with `data`, or that
 * has GraphQL errors, throws (worth another try); userErrors in the payloads are answered.
 */
final readonly class HttpServices implements Services
{
    public function __construct(
        private HttpClientInterface $http,
        private FileCatalog $catalog,
        private string $ownerToken,
    ) {
    }

    public function call(Tool $tool, array $inputs, ?string $key = null): CallAnswer
    {
        $address = $this->catalog->address($tool->service)
            ?? throw new RuntimeException("$tool->service is not running (it is not in the catalog)");
        // the call goes on in the run's trace, so what the service then announces is in its chain
        $trace = [];
        TraceContextPropagator::getInstance()->inject($trace);
        /** @var array<string, string> $trace the propagator writes header names and values */
        try {
            $response = $this->http->request('POST', $address, [
                'max_redirects' => 0, 'max_duration' => 40,
                'headers' => [...$trace, ...($key === null ? [] : ['Idempotency-Key' => $key]),
                    'authorization' => "Bearer $this->ownerToken", 'x-hub-client' => 'automations',
                    'accept' => 'application/json'],
                'json' => [
                    'query' => $tool->operation,
                    'operationName' => $tool->operationName,
                    'variables' => (object) $inputs,
                ],
                'timeout' => 30,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $exception) {
            throw new RuntimeException(
                "$tool->service could not be reached",
                0,
                $exception,
            );
        }
        try {
            $answer = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("$tool->service answered $status, not JSON", 0, $exception);
        }
        $errors = is_array($answer) ? ($answer['errors'] ?? null) : null;
        if (is_array($errors) && $errors !== []) {
            throw new RuntimeException("$tool->service returned GraphQL errors");
        }
        $data = is_array($answer) ? ($answer['data'] ?? null) : null;
        if ($status !== 200 || !is_array($data)) {
            throw new RuntimeException("$tool->service answered $status without data");
        }
        $result = [];
        $userErrors = [];
        foreach ($data as $field => $value) {
            $result[(string) $field] = $value;
            foreach (is_array($value) && is_array($value['userErrors'] ?? null) ? $value['userErrors'] : [] as $error) {
                $userErrors[] = [
                    'code' => is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : 'ERROR',
                    'message' => is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : '',
                ];
            }
        }

        return new CallAnswer($result, $userErrors);
    }
}
