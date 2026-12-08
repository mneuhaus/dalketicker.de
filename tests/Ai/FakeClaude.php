<?php

declare(strict_types=1);

namespace App\Tests\Ai;

use App\Ai\ClaudeClient;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A {@see ClaudeClient} wired to canned Messages API responses, so the AI
 * classes are tested through the real SDK parsing without any network.
 */
final class FakeClaude
{
    /** @param MockResponse|callable(string, string, array<string, mixed>): MockResponse $response */
    public static function client(MockResponse|callable $response): ClaudeClient
    {
        $http = new MockHttpClient($response instanceof MockResponse ? [$response] : $response);

        return new ClaudeClient($http, new NullLogger(), 'test-key', 'test-model');
    }

    /**
     * A Messages API answer whose content is one tool_use block per entry.
     *
     * @param list<array{0: string, 1: array<string, mixed>}> $toolCalls [tool name, input] pairs
     */
    public static function message(string $stopReason, array $toolCalls = []): MockResponse
    {
        $content = [];
        foreach ($toolCalls as $i => [$name, $input]) {
            $content[] = ['type' => 'tool_use', 'id' => 'toolu_'.$i, 'name' => $name, 'input' => $input, 'caller' => ['type' => 'direct']];
        }
        if ($content === []) {
            $content[] = ['type' => 'text', 'text' => 'Nichts zu tun.'];
        }

        return self::json(200, [
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'test-model',
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
        ]);
    }

    public static function error(int $status, string $type, string $message): MockResponse
    {
        return self::json($status, ['type' => 'error', 'error' => ['type' => $type, 'message' => $message]]);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): MockResponse
    {
        return new MockResponse((string) json_encode($body), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
    }
}
