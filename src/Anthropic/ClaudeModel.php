<?php

namespace AssistantKit\Anthropic;

use Anthropic\Client;
use Anthropic\Lib\Tools\BetaRunnableTool;
use AssistantKit\Contracts\LanguageModel;

/**
 * The model port on Claude, through Anthropic's official PHP SDK.
 *
 * The SDK is optional for the Kit: install it only when you want this layer.
 *
 *   composer require anthropic-ai/sdk guzzlehttp/guzzle
 *
 *   $model = new ClaudeModel(getenv('ANTHROPIC_API_KEY'));
 *
 * With no SDK or no key, isAvailable() is false and the assistant runs on its
 * rules alone, which is a supported mode, not an error.
 *
 * The SDK's tool runner drives the loop: Claude asks for a tool, the Kit runs
 * it through $runTool, the result goes back, until Claude answers in words.
 * A tool that throws (an unknown tool, a refused input) comes back to Claude
 * as an error result it can read and recover from.
 */
final class ClaudeModel implements LanguageModel
{
    public const DEFAULT_MODEL = 'claude-opus-5-5';

    /** The API retries a policy refusal on a fallback model itself; one request, no client logic. */
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private ?Client $client;

    /**
     * @param  string|null  $apiKey  Anthropic API key; null reads ANTHROPIC_API_KEY
     * @param  string  $model  any Claude model id, e.g. 'claude-haiku-5-5' for the lowest cost
     * @param  string  $effort  'low' suits a site chat: short, quick answers; raise it if replies fall short
     * @param  int  $maxTokens  a ceiling, not a target: you pay only for what is written
     * @param  int  $maxIterations  model calls per visitor message, tool rounds included
     * @param  Client|null  $client  a ready client (custom timeouts, middleware, tests); wins over $apiKey
     */
    public function __construct(
        ?string $apiKey = null,
        private readonly string $model = self::DEFAULT_MODEL,
        private readonly string $effort = 'low',
        private readonly int $maxTokens = 16000,
        private readonly int $maxIterations = 6,
        ?Client $client = null,
    ) {
        $this->client = $client ?? self::clientFor($apiKey ?? (getenv('ANTHROPIC_API_KEY') ?: null));
    }

    public function isAvailable(): bool
    {
        return $this->client !== null;
    }

    public function converse(string $system, array $messages, array $tools, callable $runTool): string
    {
        if ($this->client === null) {
            return '';
        }

        $history = self::history($messages);

        if ($history === []) {
            return '';
        }

        $runner = $this->client->beta->messages->toolRunner(
            maxTokens: $this->maxTokens,
            messages: $history,
            model: $this->model,
            tools: array_map(fn(array $tool): BetaRunnableTool => self::runnable($tool, $runTool), $tools),
            maxIterations: $this->maxIterations,
            extraParams: [
                'system'       => [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                'outputConfig' => ['effort' => $this->effort],
                'fallbacks'    => 'default',
                'betas'        => [self::FALLBACK_BETA],
            ],
        );

        $last = null;

        foreach ($runner as $message) {
            $last = $message;
        }

        // A refusal, or a loop that ran out of rounds while still calling tools,
        // has no answer to show: '' sends the engine to its fallback, which still
        // offers the visitor a person.
        if ($last === null || $last->stopReason === 'refusal' || $last->stopReason === 'tool_use') {
            return '';
        }

        $text = '';

        foreach ($last->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return trim($text);
    }

    private static function clientFor(?string $apiKey): ?Client
    {
        $apiKey = trim((string) $apiKey);

        if ($apiKey === '' || ! class_exists(Client::class)) {
            return null;
        }

        return new Client(apiKey: $apiKey);
    }

    /**
     * The API takes turns that start with the visitor and carry words. The
     * Kit's history window can open on an assistant turn, so that is trimmed.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @return list<array{role: string, content: string}>
     */
    private static function history(array $messages): array
    {
        $history = [];

        foreach ($messages as $message) {
            $role = $message['role'] ?? '';
            $content = trim((string) ($message['content'] ?? ''));

            if (($role !== 'user' && $role !== 'assistant') || $content === '') {
                continue;
            }

            if ($history === [] && $role !== 'user') {
                continue;
            }

            $history[] = ['role' => $role, 'content' => $content];
        }

        return $history;
    }

    /**
     * The Kit describes a tool as name, description and JSON-schema
     * `parameters`; Claude calls that schema `input_schema`.
     *
     * @param  array<string, mixed>  $tool
     */
    private static function runnable(array $tool, callable $runTool): BetaRunnableTool
    {
        $name = (string) $tool['name'];

        return new BetaRunnableTool(
            definition: [
                'name'         => $name,
                'description'  => (string) ($tool['description'] ?? ''),
                'input_schema' => $tool['parameters'] ?? ['type' => 'object', 'properties' => new \stdClass()],
            ],
            run: fn(array $input): string => self::asText($runTool($name, $input)),
        );
    }

    private static function asText(mixed $result): string
    {
        if (is_string($result)) {
            return $result;
        }

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
