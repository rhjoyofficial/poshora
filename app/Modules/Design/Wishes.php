<?php

namespace App\Modules\Design;

use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Jobs\WorkOnWish;
use App\Modules\Design\Models\Add;
use App\Modules\Design\Models\Offer;
use App\Modules\Design\Models\Turn;
use App\Modules\Shops\Models\Member;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Writer;
use App\Modules\Writing\WriterFailed;
use App\Support\Tenancy\Tenant;
use App\Support\Words;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A sentence in the chat: from the moment it is sent until its steps are in the draft.
 *
 * @phpstan-import-type Photo from Design
 * @phpstan-import-type Line from Answers
 */
final class Wishes
{
    public const LONG = 500;

    /** Wishes that brought nothing cost nothing, until there are this many in a day. */
    public const EMPTY_A_DAY = 20;

    public function __construct(
        private readonly Tenant $tenant, private readonly Writer $writer, private readonly DayBook $book, private readonly Credits $credits,
        private readonly Drafts $drafts, private readonly Carry $carry, private readonly Answers $answers, private readonly PhotoStore $store,
    ) {}

    /**
     * @param  Photo|null  $photo  already in our own store
     *
     * @throws DesignRefused
     */
    public function make(Member $by, string $said, ?array $photo, int $seen): Turn
    {
        $said = trim(Words::clean($said, true));
        if ($said === '' || mb_strlen($said) > self::LONG) {
            throw new DesignRefused($said === '' ? 'empty_wish' : 'long_wish');
        }
        $plain = $photo === null ? Answers::plain($said) : null;
        // Counting takes a moment, and nobody has to wait for it.
        $answer = $plain === null ? null : $this->answer($plain, $by);

        $turn = DB::transaction(function () use ($by, $said, $photo, $seen, $answer): Turn {
            $this->drafts->alone($seen);
            $row = ['user_id' => (int) $by->user_id, 'by_name' => (string) $by->name, 'way' => 'chat', 'said' => $said, 'base' => $this->drafts->base()];
            if ($answer !== null) {
                return Turn::query()->create($row + ['state' => 'done', 'ended_at' => now(), 'answer' => $answer]);
            }
            if (! $this->writer->isThere()) {
                throw new DesignRefused('no_writer');
            }
            if ($this->book->wishesLeft() === 0) {
                throw new DesignRefused('enough_today');
            }
            $most = $this->credits->most();
            if ($most < 1) {
                throw new DesignRefused('no_credits');
            }
            $turn = Turn::query()->create($row + ['photo' => $photo, 'state' => 'waiting']);
            $this->credits->hold($turn->id, $most);

            return $turn;
        });
        $answer === null && WorkOnWish::dispatch($this->tenant->requireShopId(), $turn->id, $by->id);

        return $turn;
    }

    /**
     * @param  array{string, string|null}  $plain
     * @return list<Line>
     */
    private function answer(array $plain, Member $by): array
    {
        try {
            return $this->answers->to($plain[0], $plain[1], $by);
        } catch (DesignRefused $e) {
            return [['say' => 'no', 'with' => ['why' => $e->reason]]];
        }
    }

    /** Asks the writer and puts what came into the draft. Runs in the worker, as the person who asked. */
    public function work(int $id, Member $by): void
    {
        // Only one worker gets it, and only once.
        if (Turn::query()->whereKey($id)->where('state', 'waiting')->update(['state' => 'working']) !== 1) {
            return;
        }
        $turn = Turn::query()->findOrFail($id);
        $entry = $this->book->begin('design', (int) $by->user_id);
        $written = null;

        try {
            $written = $this->writer->design(Brief::of($turn, $this->drafts->now()));
            $steps = is_array($written->fields['steps'] ?? null) ? $written->fields['steps'] : [];
            $this->finish($turn, $by, $steps);
            $this->book->end($entry, true, $written->read, $written->wrote);
        } catch (Throwable $e) {
            $this->book->end($entry, false, $written->read ?? 0, $written->wrote ?? 0);
            $this->fail($id, $e instanceof WriterFailed ? $e->why : 'odd');

            $e instanceof WriterFailed || throw $e;
        }
    }

    /** @param array<mixed> $steps */
    private function finish(Turn $turn, Member $by, array $steps): void
    {
        $unused = DB::transaction(function () use ($turn, $by, $steps): bool {
            // The clock may have given it up meanwhile. Then its credits are back and nothing may change.
            $now = Turn::query()->lockForUpdate()->findOrFail($turn->id);
            if ($now->state !== 'working') {
                return true;
            }
            $before = $this->drafts->now();
            ['design' => $design, 'answer' => $answer, 'offers' => $offers, 'adds' => $adds, 'ad' => $ad, 'done' => $done] = $this->carry->out($before, $steps, $by, (string) $turn->said, $turn->photo);
            foreach ($offers as $offer) {
                Offer::query()->create($offer + ['turn_id' => $turn->id]);
            }
            foreach ($adds as $add) {
                Add::query()->create($add + ['turn_id' => $turn->id]);
            }
            $ad === null || MadeAd::query()->create($ad + ['turn_id' => $turn->id, 'by_name' => $turn->by_name]);
            $changed = $design->sign() !== $before->sign();
            $now->update([
                'state' => 'done', 'ended_at' => now(), 'answer' => $answer,
                'draft' => $changed ? $design->kept() : null, 'used' => $this->credits->settle($turn->id, $done === 0 && $this->credits->emptyToday() >= self::EMPTY_A_DAY ? 1 : $done),
            ]);

            return $turn->photo !== null && ! in_array(true, array_column($adds, 'with_photo'), true) && ! str_contains((string) json_encode($design->kept()), $turn->photo['path']);
        });
        $unused && $this->dropPhoto($turn);
    }

    /** Nothing has changed and nothing is paid. False when it was over already. */
    public function fail(int $id, string $why): bool
    {
        return $this->giveUp($id, $why, fn (Turn $turn): int => 0);
    }

    /**
     * The person does not want to wait. What the company outside has begun we have to pay, so it is not for nothing:
     * one credit for a wish, all of them for a drawing.
     */
    public function stop(int $id): bool
    {
        return $this->giveUp($id, 'stopped', fn (Turn $turn): int => match (true) {
            $turn->state === 'waiting' => 0,
            $turn->way === 'chat' => 1,
            default => PHP_INT_MAX,
        });
    }

    /** @param Closure(Turn): int $cost */
    private function giveUp(int $id, string $why, Closure $cost): bool
    {
        $turn = DB::transaction(function () use ($id, $why, $cost): ?Turn {
            $turn = Turn::query()->lockForUpdate()->find($id);
            if ($turn === null || ! in_array($turn->state, ['waiting', 'working'], true)) {
                return null;
            }
            $turn->update(['state' => 'failed', 'ended_at' => now(), 'answer' => [['say' => "failed.$why"]], 'used' => $this->credits->settle($id, $cost($turn))]);

            return $turn;
        });
        $turn === null || $this->dropPhoto($turn);

        return $turn !== null;
    }

    private function dropPhoto(Turn $turn): void
    {
        $turn->photo === null || $this->store->drop($turn->photo['path']);
    }
}
