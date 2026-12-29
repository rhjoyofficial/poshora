<?php

namespace App\Modules\Shops\Actions;

use Illuminate\Support\Facades\DB;

final class AcceptInvites
{
    /** @return int how many shops the person just joined */
    public function __invoke(): int
    {
        return (int) DB::scalar('select accept_invites()');
    }
}
