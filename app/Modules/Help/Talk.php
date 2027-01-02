<?php

namespace App\Modules\Help;

use App\Modules\Returns\PrivatePhotos;
use App\Modules\Returns\ReturnRefused;
use App\Support\Counter;
use App\Support\Tenancy\Tenant;
use App\Support\Typed;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** One talk between a shop and us. Both sides read and write it here, for the shop that is open. */
final class Talk
{
    private const PER_PAGE = 50;

    public function __construct(private readonly PrivatePhotos $photos) {}

    /**
     * Whoever reads the newest page has seen what the other side wrote.
     *
     * @param  callable(HelpMessage): string  $photo  the address of a photo
     * @return array{messages: list<array<string, mixed>>, older: int|null, newest: bool, from: string, to: string}
     */
    public function page(Request $request, bool $asUs, callable $photo): array
    {
        $before = Typed::text($request, 'before');
        $before = preg_match('/^[0-9]{1,18}$/D', $before) === 1 ? (int) $before : null;
        $found = HelpMessage::query()->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1)->get();
        $shown = $found->take(self::PER_PAGE)->reverse()->values();

        if ($before === null && $shown->isNotEmpty()) {
            // Only what is on the page: a message that came a moment later is still new.
            HelpMessage::query()->where('from_us', ! $asUs)->whereNull('seen_at')->where('id', '<=', $shown->last()->id)->update(['seen_at' => now()]);
        }

        return [
            'messages' => array_values($shown->map(fn (HelpMessage $one) => [
                'id' => $one->id, 'from_us' => $one->from_us, 'name' => $one->from_us && ! $asUs ? null : $one->by_name, 'body' => $one->body,
                'photo' => $one->photo === null ? null : $photo($one), 'at' => $one->created_at->toIso8601String(), 'seen' => $one->seen_at !== null,
            ])->all()),
            'older' => $found->count() > self::PER_PAGE ? $shown->first()?->id : null,
            'newest' => $before === null,
            'from' => self::hour('from'), 'to' => self::hour('to'),
        ];
    }

    private const PHOTOS_A_DAY = 30;

    public function say(Request $request, bool $asUs, ?string $name): void
    {
        $data = $request->validate([
            'body' => ['nullable', 'required_without:photo', 'string', 'max:2000'],
            'photo' => ['nullable', 'file', 'max:12288'],
        ], ['body.required_without' => __('help.empty')], ['body' => __('ui.help.write'), 'photo' => __('ui.help.photo')]);
        $photo = $data['photo'] ?? null;
        // Each one is kept for a year.
        if ($photo instanceof UploadedFile && ! $asUs && Counter::hit('help-photos:'.app(Tenant::class)->requireShopId(), 86400) > self::PHOTOS_A_DAY) {
            throw ValidationException::withMessages(['photo' => __('help.many_photos')]);
        }

        try {
            $this->photos->keep($photo instanceof UploadedFile ? [$photo] : [], fn (array $names) => HelpMessage::query()->create([
                'from_us' => $asUs, 'by_name' => $name, 'body' => $data['body'] ?? null, 'photo' => $names[0] ?? null,
            ]));
        } catch (ReturnRefused) {
            throw ValidationException::withMessages(['photo' => __('help.no_photo')]);
        }
    }

    public function photo(int $message): Response
    {
        $name = HelpMessage::query()->findOrFail($message)->photo ?? abort(404);

        return response($this->photos->read($name) ?? abort(404), 200, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** Is there an answer that nobody in the shop has seen? */
    public static function hasNews(): bool
    {
        return HelpMessage::query()->where('from_us', true)->whereNull('seen_at')->exists();
    }

    private static function hour(string $which): string
    {
        return Carbon::createFromTime((int) config("poshora.help.$which"))->format('g A');
    }
}
