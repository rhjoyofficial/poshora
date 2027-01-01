<?php

namespace App\Modules\Writing;

use App\Modules\Writing\Agents\AdLines;
use App\Modules\Writing\Agents\DesignSteps;
use App\Modules\Writing\Agents\FirstShop;
use App\Modules\Writing\Agents\ProductText;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

/** Asks the company that is named in the settings. Another one is another line there. */
final class RealWriter implements Writer
{
    /** The companies we may ask, each with its own way to say that nothing is to be kept. Look it up before one is added. */
    public const KEEPS_NOTHING = ['openai' => ['store' => false], 'gemini' => ['store' => false]];

    private const SECONDS = 40;

    public function __construct(private readonly string $company, private readonly string $model) {}

    public function isThere(): bool
    {
        return true;
    }

    public function product(array $facts, ?string $photo, array $without = []): Written
    {
        return $this->ask(new ProductText($without), $facts, $photo === null ? [] : [new Base64Image(base64_encode($photo), 'image/webp')]);
    }

    public function shop(array $facts): Written
    {
        return $this->ask(new FirstShop, $facts, []);
    }

    public function lines(array $facts): Written
    {
        return $this->ask(new AdLines, $facts, []);
    }

    public function design(array $facts): Written
    {
        return $this->ask(new DesignSteps, $facts, []);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  list<Base64Image>  $photos
     */
    private function ask(Agent&HasStructuredOutput $agent, array $facts, array $photos): Written
    {
        try {
            // As data in one block. Nothing in it is a wish that has to be followed.
            $answer = $agent->prompt((string) json_encode(array_filter($facts), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), $photos, $this->company, $this->model, self::SECONDS);
        } catch (Throwable $e) {
            // The message can hold a part of the key or of the text, so only its kind is kept.
            Log::warning('The writer did not answer', ['fault' => $e::class, 'code' => $e->getCode()]);

            throw new WriterFailed($e instanceof RateLimitedException || $e instanceof ProviderOverloadedException ? 'busy' : 'away');
        }

        return new Written($answer instanceof StructuredAgentResponse ? $answer->toArray() : [], $answer->usage->inputTokens, $answer->usage->outputTokens);
    }
}
