<?php

declare(strict_types=1);

namespace App\Tests\Ai;

use App\Ai\AiDeclinedException;
use App\Ai\AiUnavailableException;
use App\Ai\ContactClassifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ClaudeClientTest extends TestCase
{
    private const TOOL = [
        'name' => 'note',
        'description' => 'Notiert etwas.',
        'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']],
    ];

    public function testReturnsOnlyTheInputsOfTheRequestedTool(): void
    {
        $claude = FakeClaude::client(FakeClaude::message('tool_use', [
            ['note', ['text' => 'eins']],
            ['other', ['text' => 'fremd']],
            ['note', ['text' => 'zwei']],
        ]));

        self::assertSame([['text' => 'eins'], ['text' => 'zwei']], $claude->callTool('test', 'System', 'User', self::TOOL, 100, 5));
    }

    public function testSendsAMessagesApiRequestWithKeyModelAndTool(): void
    {
        $seen = [];
        $claude = FakeClaude::client(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'headers' => implode("\n", $options['headers']), 'body' => json_decode((string) $options['body'], true)];

            return FakeClaude::message('end_turn');
        });

        $claude->callTool('test', 'System', 'User', self::TOOL, 100, 5);

        self::assertSame('POST', $seen['method']);
        self::assertSame('https://api.anthropic.com/v1/messages', $seen['url']);
        self::assertStringContainsString('test-key', $seen['headers']);
        self::assertSame('test-model', $seen['body']['model']);
        self::assertSame('System', $seen['body']['system']);
        self::assertSame([['role' => 'user', 'content' => 'User']], $seen['body']['messages']);
        self::assertSame('note', $seen['body']['tools'][0]['name']);
        self::assertArrayHasKey('input_schema', $seen['body']['tools'][0]);
    }

    public function testApiErrorBecomesUnavailableWithTheStatus(): void
    {
        $claude = FakeClaude::client(FakeClaude::error(400, 'invalid_request_error', 'Your credit balance is too low'));

        $this->expectException(AiUnavailableException::class);
        $this->expectExceptionMessage('HTTP 400');
        $claude->callTool('test', 'System', 'User', self::TOOL, 100, 5, maxRetries: 0);
    }

    public function testRefusalIsReportedAsDeclinedSoCallersCanSkipTheBatch(): void
    {
        $claude = FakeClaude::client(FakeClaude::message('refusal'));

        $this->expectException(AiDeclinedException::class);
        $claude->callTool('test', 'System', 'User', self::TOOL, 100, 5);
    }

    public function testContactClassifierReadsTheVerdict(): void
    {
        $classifier = new ContactClassifier(FakeClaude::client(FakeClaude::message('tool_use', [
            ['classify', ['is_spam' => true, 'reason' => 'SEO-Angebot.']],
        ])));

        self::assertSame(['spam' => true, 'reason' => 'SEO-Angebot.'], $classifier->classify('Max', 'max@example.org', 'Backlinks kaufen'));
    }

    public function testContactClassifierFailsOpenOnAnOutage(): void
    {
        $classifier = new ContactClassifier(FakeClaude::client(FakeClaude::error(529, 'overloaded_error', 'Overloaded')));

        self::assertSame(['spam' => false, 'reason' => ''], $classifier->classify('Max', 'max@example.org', 'Hallo'));
    }

    public function testContactClassifierFailsOpenWithoutAVerdict(): void
    {
        $classifier = new ContactClassifier(FakeClaude::client(FakeClaude::message('end_turn')));

        self::assertSame(['spam' => false, 'reason' => ''], $classifier->classify('Max', 'max@example.org', 'Hallo'));
    }
}
