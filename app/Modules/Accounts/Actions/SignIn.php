<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\SecondStep;
use App\Support\Audit\AuditLog;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class SignIn
{
    public function __construct(
        private readonly Tenant $tenant,
        private readonly AuditLog $audit,
        private readonly SecondStep $second,
    ) {}

    /** @return bool false when the person still owes the second step */
    public function __invoke(User $user, Request $request, string $way): bool
    {
        $this->tenant->actAs($user->id);

        if ($this->second->isOn($user)) {
            // A new session name here as well: this one now knows more than before.
            $request->session()->regenerate();
            $request->session()->put('second', ['user' => $user->id, 'way' => $way, 'at' => now()->getTimestamp()]);

            return false;
        }
        $this->open($user, $request, $way);

        return true;
    }

    /** Everything that was asked for is proved. */
    public function open(User $user, Request $request, string $way): void
    {
        // A new account does not carry its empty columns yet, and login reads one.
        Auth::login($user->refresh(), remember: true);
        $request->session()->regenerate();
        $request->session()->put(['signed_in_at' => now()->getTimestamp(), 'proved_at' => now()->getTimestamp()]);

        $this->tenant->actAs($user->id);
        $this->audit->write('person.signed_in', $user, after: ['way' => $way]);
    }
}
