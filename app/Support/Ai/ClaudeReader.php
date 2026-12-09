<?php

namespace App\Support\Ai;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;
use RuntimeException;

/**
 * The one way ProcurPilot talks to Claude (docs/ai-plan.md): a structured JSON answer
 * to one request, with how many tokens it used. Every AI job extends this, so the
 * key, model, timeouts and cost are handled once.
 *
 * Tests replace `ask()`, so they never call the API.
 */
abstract class ClaudeReader
{
    /** Claude Opus 5.5, US dollars per million tokens */
    private const PRICE_IN = 4.0;

    private const PRICE_OUT = 20.0;

    public function enabled(): bool
    {
        return (bool) config('services.anthropic.enabled') && filled(config('services.anthropic.key'));
    }

    protected function model(): string
    {
        return (string) config('services.anthropic.model');
    }

    /**
     * One request to Claude.
     *
     * @param  string|list<array<string, mixed>>  $content  the user message: text, or content blocks (documents, images, text)
     * @param  array<string, mixed>  $schema  JSON schema the answer must follow
     * @return array{0: array<string, mixed>, 1: int, 2: int} the JSON answer, input tokens, output tokens
     *
     * @throws RuntimeException when Claude can't answer; callers fall back to the rules without AI.
     */
    protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
    {
        // A long answer can take minutes; PHP's 30-second web limit would cut it off mid-way.
        // Restarts the clock for each call, to just past the client's own 280-second timeout.
        set_time_limit(300);
        $message = $this->client()->messages->create(
            model: $this->model(),
            maxTokens: $maxTokens,
            system: $system,
            messages: [['role' => 'user', 'content' => $content]],
            outputConfig: ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        );

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('Claude declined to read this.');
        }
        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('The answer was too long for one reading.');
        }

        $json = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json = json_decode($block->text, true);
                break;
            }
        }
        if (! is_array($json)) {
            throw new RuntimeException('Claude returned something that could not be read.');
        }

        return [$json, (int) $message->usage->inputTokens, (int) $message->usage->outputTokens];
    }

    protected static function cost(int $in, int $out): float
    {
        return round(($in * self::PRICE_IN + $out * self::PRICE_OUT) / 1_000_000, 4);
    }

    private function client(): Client
    {
        return new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: [
                // A long tender pack can take a few minutes to read.
                'transporter' => new GuzzleClient(['timeout' => 280]),
                'maxRetries' => 1,
            ],
        );
    }

    /**
     * Helpers for writing JSON schemas: every property required, nothing extra.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    protected static function object(array $props): array
    {
        return ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    protected static function nullableEnum(array $values): array
    {
        return ['anyOf' => [['type' => 'string', 'enum' => $values], ['type' => 'null']]];
    }
}
