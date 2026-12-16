<?php

declare(strict_types=1);

namespace App\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Messages\ToolUseBlock;
use Anthropic\RequestOptions;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The one place that talks to the Claude API (official Anthropic SDK). All AI
 * passes are the same shape — a system prompt, a block of untrusted data, one
 * tool the model calls once per finding — so this offers exactly that:
 * {@see callTool} returns the inputs of the tool calls. Nothing here writes to
 * the database; applying the results is the callers' business.
 */
final class ClaudeClient
{
    private ?Client $client = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(ANTHROPIC_API_KEY)%')] private readonly string $apiKey,
        #[Autowire('%env(ANTHROPIC_MODEL)%')] private readonly string $model,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim($this->apiKey) !== '';
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Ask the model to work through $user and report via $tool.
     *
     * @param array{name: string, description: string, inputSchema: array<string, mixed>, strict?: bool} $tool
     * @param string $task       short label for the log ("dedup", "categorize", …)
     * @param int    $maxRetries retries on 429/5xx/connection errors (with
     *                           backoff, honouring Retry-After); 0 for calls
     *                           that run inside a web request
     * @param string $effort     "low" for the nightly passes over short event texts;
     *                           reading a whole page may ask for more
     *
     * @return list<array<string, mixed>> the input of every call to $tool, in order
     *
     * @throws AiDeclinedException    when the model declined this request
     * @throws AiUnavailableException when the API is unreachable, errors out,
     *                                or the answer was cut off
     */
    public function callTool(string $task, string $system, string $user, array $tool, int $maxTokens, float $timeout, int $maxRetries = 2, string $effort = 'low'): array
    {
        try {
            $message = $this->client()->messages->create(
                maxTokens: $maxTokens,
                messages: [['role' => 'user', 'content' => $user]],
                model: $this->model,
                system: $system,
                tools: [$tool],
                // Sorting and summarizing short event texts needs no deep
                // reasoning; low effort keeps the nightly passes cheap.
                outputConfig: ['effort' => $effort],
                requestOptions: RequestOptions::with(maxRetries: $maxRetries, transporter: $this->transporter($timeout)),
            );
        } catch (APIStatusException $e) {
            $this->logger->error(sprintf('AI %s API error', $task), ['status' => $e->status, 'type' => $e->type?->value, 'message' => $e->getMessage()]);

            throw new AiUnavailableException(sprintf('KI-API-Fehler (HTTP %d).', $e->status), 0, $e);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('AI %s request failed: %s', $task, $e->getMessage()));

            throw new AiUnavailableException('KI-Anfrage fehlgeschlagen: '.$e->getMessage(), 0, $e);
        }

        // A cut-off answer may be missing calls. Treat it as an outage so the
        // caller retries the batch instead of recording a partial result.
        if ($message->stopReason === 'max_tokens') {
            $this->logger->error(sprintf('AI %s response truncated', $task));

            throw new AiUnavailableException('KI-Antwort abgeschnitten (max_tokens erreicht).');
        }
        if ($message->stopReason === 'refusal') {
            $this->logger->error(sprintf('AI %s request declined', $task), ['category' => $message->stopDetails?->category]);

            throw new AiDeclinedException('KI hat die Anfrage abgelehnt.');
        }

        $calls = [];
        foreach ($message->content as $block) {
            if ($block instanceof ToolUseBlock && $block->name === $tool['name']) {
                $calls[] = $block->input;
            }
        }

        return $calls;
    }

    private function client(): Client
    {
        // Key and endpoint are passed explicitly: left to itself the SDK reads
        // ANTHROPIC_BASE_URL and friends from the environment, and a developer
        // shell that points those at a local proxy would hijack the calls.
        return $this->client ??= new Client(
            apiKey: $this->apiKey,
            baseUrl: 'https://api.anthropic.com',
            requestOptions: RequestOptions::with(transporter: new Psr18Client($this->http)),
        );
    }

    /**
     * The SDK leaves timeouts to the HTTP client it is given, so the limit is
     * set here: on the wait for data and on the request as a whole.
     */
    private function transporter(float $timeout): Psr18Client
    {
        return new Psr18Client($this->http->withOptions(['timeout' => $timeout, 'max_duration' => $timeout]));
    }
}
