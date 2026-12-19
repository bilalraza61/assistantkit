<?php

namespace AssistantKit\Tests;

use Anthropic\Client;
use AssistantKit\Anthropic\ClaudeModel;
use AssistantKit\Assistant;
use AssistantKit\Demo\FakeCatalogue;
use AssistantKit\Demo\MemoryLeadSink;
use AssistantKit\Demo\MemoryStore;
use AssistantKit\Pack\RulesPack;
use AssistantKit\Tools\ToolError;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * The Claude adapter, against canned API replies: no key, no network, no cost.
 * Skipped when the optional SDK is not installed, like the adapter itself.
 */
class ClaudeModelTest extends TestCase
{
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        if (! class_exists(Client::class) || ! class_exists(GuzzleClient::class)) {
            $this->markTestSkipped('composer require anthropic-ai/sdk guzzlehttp/guzzle to run the Claude adapter tests');
        }
    }

    public function test_no_key_means_rules_only(): void
    {
        $model = new ClaudeModel(apiKey: '');

        $this->assertFalse($model->isAvailable());
        $this->assertSame('', $model->converse('system', [['role' => 'user', 'content' => 'hi']], [], fn() => null));
    }

    public function test_a_key_makes_it_available(): void
    {
        $this->assertTrue((new ClaudeModel(apiKey: 'sk-ant-test'))->isAvailable());
    }

    public function test_it_runs_the_tool_claude_asks_for_and_returns_the_answer(): void
    {
        $calls = [];
        $model = $this->model([
            $this->reply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'search_items', 'input' => ['area' => 'Dubai Marina']]], 'tool_use'),
            $this->reply([['type' => 'text', 'text' => 'Two flats are free in Dubai Marina.']], 'end_turn'),
        ]);

        $text = $model->converse(
            'You answer for the agency.',
            [['role' => 'user', 'content' => 'what is free in the marina?']],
            [['name' => 'search_items', 'description' => 'Search the listings.', 'parameters' => ['type' => 'object', 'properties' => ['area' => ['type' => 'string']]]]],
            function (string $name, array $input) use (&$calls): array {
                $calls[] = [$name, $input];

                return [['title' => '2-bedroom apartment', 'price' => 'AED 2,100,000']];
            },
        );

        $this->assertSame('Two flats are free in Dubai Marina.', $text);
        $this->assertSame([['search_items', ['area' => 'Dubai Marina']]], $calls);

        // The tool's result went back to Claude as JSON text, on the right call.
        $second = $this->body(1);
        $result = end($second['messages'])['content'][0];
        $this->assertSame('tool_result', $result['type']);
        $this->assertSame('toolu_1', $result['tool_use_id']);
        $this->assertStringContainsString('AED 2,100,000', json_encode($result['content'], JSON_UNESCAPED_UNICODE));
    }

    public function test_the_request_carries_the_prompt_tools_effort_and_fallback(): void
    {
        $model = $this->model([$this->reply([['type' => 'text', 'text' => 'Hello.']], 'end_turn')]);

        $model->converse(
            'You answer for the agency.',
            [['role' => 'user', 'content' => 'hello']],
            [['name' => 'get_item', 'description' => 'One listing.', 'parameters' => ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']]]]],
            fn() => null,
        );

        $body = $this->body(0);

        $this->assertSame(ClaudeModel::DEFAULT_MODEL, $body['model']);
        $this->assertSame('You answer for the agency.', $body['system'][0]['text']);
        $this->assertSame('ephemeral', $body['system'][0]['cache_control']['type']);
        $this->assertSame('get_item', $body['tools'][0]['name']);
        $this->assertArrayHasKey('input_schema', $body['tools'][0]);
        $this->assertSame('low', $body['output_config']['effort']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $this->sent[0]['request']->getHeaderLine('anthropic-beta'));
    }

    public function test_the_history_starts_with_the_visitor(): void
    {
        $model = $this->model([$this->reply([['type' => 'text', 'text' => 'Yes.']], 'end_turn')]);

        $model->converse('system', [
            ['role' => 'assistant', 'content' => 'An earlier answer cut off by the history window.'],
            ['role' => 'user', 'content' => 'is parking included?'],
        ], [], fn() => null);

        $messages = $this->body(0)['messages'];

        $this->assertCount(1, $messages);
        $this->assertSame('user', $messages[0]['role']);
    }

    public function test_a_refusal_hands_back_to_the_fallback(): void
    {
        $model = $this->model([$this->reply([['type' => 'text', 'text' => '']], 'refusal')]);

        $this->assertSame('', $model->converse('system', [['role' => 'user', 'content' => 'x']], [], fn() => null));
    }

    public function test_a_tool_error_goes_back_to_claude_as_an_error_result(): void
    {
        $model = $this->model([
            $this->reply([['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'book_viewing', 'input' => []]], 'tool_use'),
            $this->reply([['type' => 'text', 'text' => 'I cannot book that here.']], 'end_turn'),
        ]);

        $text = $model->converse(
            'system',
            [['role' => 'user', 'content' => 'book me in']],
            [['name' => 'book_viewing', 'description' => 'Book.', 'parameters' => ['type' => 'object', 'properties' => new \stdClass()]]],
            fn() => throw new ToolError('That tool is not enabled for this site: book_viewing'),
        );

        $result = end($this->body(1)['messages'])['content'][0];

        $this->assertSame('I cannot book that here.', $text);
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('not enabled', $result['content']);
    }

    public function test_the_engine_hands_claude_only_what_the_rules_cannot_answer(): void
    {
        $model = $this->model([
            $this->reply([['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'search_items', 'input' => ['area' => 'Dubai Marina']]], 'tool_use'),
            $this->reply([['type' => 'text', 'text' => 'For a family, the 4-bedroom villa in Dubai Marina has the space.']], 'end_turn'),
        ]);

        $root = dirname(__DIR__);
        $assistant = new Assistant(
            new FakeCatalogue(),
            new MemoryStore(),
            new MemoryLeadSink(),
            RulesPack::load($root . '/packs/property.php'),
            require $root . '/config/assistant.php',
            $model,
        );

        // A rule answers this one: Claude is never called.
        $rule = $assistant->reply('chat-1', 'what is your phone number');
        // An opinion is not a rule: Claude answers, after searching the real catalogue.
        $ai = $assistant->reply('chat-1', 'which area is better for a family with kids?');

        $this->assertSame('rule:agency_contact', $rule->kind);
        $this->assertSame('ai', $ai->kind);
        $this->assertStringContainsString('4-bedroom villa', $ai->text);
        $this->assertCount(2, $this->sent, 'one tool round and one answer, nothing for the rule');

        // The catalogue's own search result is what went back to Claude.
        $result = end($this->body(1)['messages'])['content'][0];
        $this->assertStringContainsString('Dubai Marina', json_encode($result['content'], JSON_UNESCAPED_UNICODE));
    }

    /** @param list<Response> $responses */
    private function model(array $responses): ClaudeModel
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        $client = new Client(
            apiKey: 'sk-ant-test',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        );

        return new ClaudeModel(client: $client);
    }

    /** @param list<array<string, mixed>> $content */
    private function reply(array $content, string $stopReason): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id'            => 'msg_' . bin2hex(random_bytes(4)),
            'type'          => 'message',
            'role'          => 'assistant',
            'model'         => ClaudeModel::DEFAULT_MODEL,
            'content'       => $content,
            'stop_reason'   => $stopReason,
            'stop_sequence' => null,
            'usage'         => ['input_tokens' => 10, 'output_tokens' => 5],
        ]));
    }

    /** @return array<string, mixed> */
    private function body(int $index): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }
}
