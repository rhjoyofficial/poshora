<?php

namespace App\Modules\Design;

use App\Modules\Design\Models\OwnPage;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Models\Version;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** What buyers see now, and the only door through which it changes once a shop is open. */
final class LiveDesign
{
    public function __construct(private readonly AuditLog $audit) {}

    public function now(?ShopFront $front = null): Design
    {
        $front ??= ShopFront::mine();

        return Design::read([
            'look' => $front->look, 'colour' => $front->colour, 'headline' => $front->headline, 'intro' => $front->intro,
            'photo' => $front->picture === null ? null : ['path' => $front->picture, 'width' => (int) $front->picture_width, 'height' => (int) $front->picture_height],
            'sections' => $front->sections,
            'pages' => OwnPage::query()->orderBy('position')->get(['address', 'title', 'text', 'foot'])->toArray(),
        ]);
    }

    /**
     * Puts the draft in front of the buyers.
     *
     * @param  int  $seen  the turn whose draft the person was looking at
     *
     * @throws DesignRefused
     */
    public function publish(int $seen, string $byName): void
    {
        DB::transaction(function () use ($seen, $byName): void {
            // Everybody who changes the front waits here.
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            // Asked first: a wish that ends between the two questions is then seen by the second one.
            if (Turn::busy()) {
                throw new DesignRefused('busy');
            }
            $turn = Turn::withDraft() ?? throw new DesignRefused('no_draft');
            if ($turn->id !== $seen) {
                throw new DesignRefused('draft_moved');
            }
            $old = $this->now($front);
            if ($turn->base !== $old->sign()) {
                throw new DesignRefused('live_moved');
            }

            $new = Design::read((array) $turn->draft);
            // What is live now is kept too when nobody put it there from here, as on the first day. So there is always a way back.
            Version::query()->orderByDesc('id')->value('sign') === $old->sign() || Version::query()->create(['by_name' => null, 'sign' => $old->sign(), 'design' => $old->kept()]);
            Version::query()->create(['by_name' => $byName, 'sign' => $new->sign(), 'design' => $new->kept()]);
            $this->write($front, $new);
            $this->remember($new);
            $this->close();
            $this->audit->write('design.live', $front, ['sign' => $old->sign()], ['sign' => $new->sign()]);
        });
    }

    /**
     * Throws the draft away. What it cost stays paid.
     *
     * @param  int  $seen  nobody throws away what somebody else has added meanwhile
     */
    public function drop(int $seen): void
    {
        DB::transaction(function () use ($seen): void {
            ShopFront::query()->lockForUpdate()->firstOrFail();
            if (Turn::busy()) {
                throw new DesignRefused('busy');
            }
            if ((Turn::withDraft()->id ?? 0) !== $seen) {
                throw new DesignRefused('draft_moved');
            }
            $this->close();
        });
    }

    private function close(): void
    {
        Turn::open()->update(['closed_at' => now()]);
    }

    /** Puts everything of a design into the row, except the own pages. Nothing is saved. */
    public static function fill(ShopFront $front, Design $design): ShopFront
    {
        return $front->fill([
            'look' => $design->look, 'colour' => $design->colour, 'headline' => $design->headline ?: null, 'intro' => $design->intro ?: null,
            'picture' => $design->photo['path'] ?? null, 'picture_width' => $design->photo['width'] ?? null, 'picture_height' => $design->photo['height'] ?? null,
            'sections' => $design->sections,
        ]);
    }

    /** A picture that came by the chat is in the library too, once buyers see it. */
    private function remember(Design $new): void
    {
        foreach ([$new->photo, ...array_column($new->sections, 'photo')] as $photo) {
            $photo === null || ShopPicture::query()->firstOrCreate(['path' => $photo['path']], $photo);
        }
    }

    private function write(ShopFront $front, Design $new): void
    {
        self::fill($front, $new)->save();
        OwnPage::query()->delete();
        foreach ($new->pages as $position => $page) {
            OwnPage::query()->create($page + ['position' => $position]);
        }
    }
}
