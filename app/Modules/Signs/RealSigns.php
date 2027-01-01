<?php

namespace App\Modules\Signs;

use App\Modules\Writing\WriterFailed;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Image;
use Laravel\Ai\PendingResponses\PendingImageGeneration;
use Laravel\Ai\Responses\Data\GeneratedImage;
use Throwable;

/** Asks the company that is named in the settings. */
final class RealSigns implements SignMaker
{
    /** How each company is asked for all at once, with its own full check of what is asked for. Look it up before one is added. */
    public const ASKED = ['openai' => [
        'logo' => ['n' => 4, 'background' => 'transparent', 'output_format' => 'png', 'moderation' => 'auto'],
        'ground' => ['n' => 2, 'background' => 'opaque', 'output_format' => 'jpeg', 'moderation' => 'auto'],
    ]];

    /** Less than the worker has, so that it can still say what happened. */
    private const SECONDS = 70;

    public function __construct(private readonly string $company, private readonly string $model) {}

    public function isThere(): bool
    {
        return true;
    }

    public function draw(string $about, string $colour): Drawn
    {
        return $this->ask(Image::of(self::order($about, $colour))->square(), Subject::Logo);
    }

    public function scenes(string $about): Drawn
    {
        return $this->ask(Image::of(self::place($about))->portrait(), Subject::Ground);
    }

    private function ask(PendingImageGeneration $order, Subject $what): Drawn
    {
        try {
            $answer = $order->quality('medium')->timeout(self::SECONDS)->withProviderOptions(self::ASKED[$this->company][$what->value])->generate($this->company, $this->model);
        } catch (Throwable $e) {
            // The message can hold a part of the key or of the text, so only its kind is kept.
            Log::warning('No sign was drawn', ['fault' => $e::class, 'code' => $e->getCode()]);

            throw new WriterFailed(match (true) {
                $e instanceof RateLimitedException, $e instanceof ProviderOverloadedException => 'busy',
                // It does not want to draw this.
                $e->getCode() === 400 => 'refused',
                default => 'away',
            });
        }

        return new Drawn(array_values($answer->images->map(fn (GeneratedImage $one): string => $one->content())->all()), $answer->usage->inputTokens, $answer->usage->outputTokens);
    }

    private static function place(string $about): string
    {
        $about = json_encode($about, JSON_UNESCAPED_UNICODE);

        return <<<TEXT
            A photograph of an empty place, to stand behind a product on an advertisement of a small shop in Bangladesh.
            The place or the mood, as the shop owner put it, only as a theme: $about
            Everyday and real, as taken with a phone in soft daylight. Calm in the centre, where the photo of the product will be laid over it. Interest only near the edges.
            No product for sale, no package, no person, no hand, no animal.
            No letters, words or digits in any script. No sign of a company, a state or a religion. No frame, no collage, no watermark.
            TEXT;
    }

    private static function order(string $about, string $colour): string
    {
        $about = json_encode($about, JSON_UNESCAPED_UNICODE);

        return <<<TEXT
            One simple sign for a small shop, to stand beside its name at the top of a page.
            What the shop is about, as its owner put it, only as a theme for the sign: $about
            One symbol in the centre with some clear space around it. Flat shapes, one colour, $colour. Bold enough to be clear at 32 pixels.
            Fully transparent background, clean edges.
            No letters, words or digits in any script. No faces. No sign of a company, a state or a religion. No frame, shadow, scene or watermark.
            TEXT;
    }
}
