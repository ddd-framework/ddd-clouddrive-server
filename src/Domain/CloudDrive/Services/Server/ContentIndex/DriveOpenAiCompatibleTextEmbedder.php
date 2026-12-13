<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * An OpenAI-compatible `POST <url>/v1/embeddings` (text-embeddings-inference, vLLM, llama.cpp, Ollama, a provider):
 * the model and its dimension from the settings, the URL a platform value, the key a secret. Vectors are normalised
 * (cosine in the engine).
 */
#[Exclude]
class DriveOpenAiCompatibleTextEmbedder implements DriveTextEmbedder
{
    protected ?HttpClientInterface $httpClient = null;

    public function __construct(
        protected string $baseUrl,
        protected ?string $apiKey,
        protected string $model,
        protected int $dimensions,
        protected bool $isLeavingCluster = false
    ) {
    }

    public function embedTexts(array $texts, float $timeoutSeconds): array
    {
        if ($texts === []) {
            return [];
        }
        // never an empty input on the wire (an empty list or a null is a 400 at Ollama, an empty text one at
        // text-embeddings-inference): refused here, before any request
        foreach (array_values($texts) as $textIndex => $text) {
            if (!is_string($text) || trim($text) === '') {
                throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, "text {$textIndex} is empty: not sent to the embedder");
            }
        }
        $headers = ['Accept' => 'application/json'];
        if ($this->apiKey !== null && $this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }
        try {
            $response = $this->getHttpClient()->request('POST', $this->baseUrl . '/v1/embeddings', [
                'headers' => $headers,
                'json' => ['model' => $this->model, 'input' => array_values($texts)],
                'timeout' => $timeoutSeconds,
                'max_duration' => $timeoutSeconds,
            ]);
            $statusCode = $response->getStatusCode();
            if ($statusCode >= 300) {
                throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, "the embedder answered {$statusCode}: " . substr($response->getContent(false), 0, 300));
            }
            $decoded = json_decode($response->getContent(false), true);
        } catch (DriveContentIndexUnavailableException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            throw DriveContentIndexUnavailableException::isTimeoutThrowable($throwable)
                ? DriveContentIndexUnavailableException::withTimeoutReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, $throwable->getMessage())
                : DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, $throwable->getMessage());
        }
        $vectorsByIndex = [];
        foreach (is_array($decoded['data'] ?? null) ? $decoded['data'] : [] as $position => $embeddingData) {
            $vector = $embeddingData['embedding'] ?? null;
            if (!is_array($vector)) {
                continue;
            }
            $vectorsByIndex[(int)($embeddingData['index'] ?? $position)] = static::normaliseVector(array_slice(array_map('floatval', $vector), 0, $this->dimensions));
        }
        $vectors = [];
        foreach (array_keys(array_values($texts)) as $textIndex) {
            if (!isset($vectorsByIndex[$textIndex]) || count($vectorsByIndex[$textIndex]) !== $this->dimensions) {
                throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, "the embedder answered no vector of {$this->dimensions} dimensions for text {$textIndex}");
            }
            $vectors[] = $vectorsByIndex[$textIndex];
        }
        return $vectors;
    }

    public function isLeavingCluster(): bool
    {
        return $this->isLeavingCluster;
    }

    /**
     * @param float[] $vector
     * @return float[]
     */
    public static function normaliseVector(array $vector): array
    {
        $length = sqrt(array_sum(array_map(static fn (float $value): float => $value * $value, $vector)));
        return $length > 0.0 ? array_map(static fn (float $value): float => $value / $length, $vector) : $vector;
    }

    protected function getHttpClient(): HttpClientInterface
    {
        return $this->httpClient ??= HttpClient::create();
    }

    public function setHttpClient(HttpClientInterface $httpClient): void
    {
        $this->httpClient = $httpClient;
    }
}
