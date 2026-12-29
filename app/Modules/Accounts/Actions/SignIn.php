<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\User;
use App\Modules\Shops\Actions\AcceptInvites;
use App\Support\Audit\AuditLog;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class SignIn
{
    public function __construct(
        private readonly Tenant $tenant,
        private readonly AcceptInvites $acceptInvites,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(User $user, Request $request, string $way): void
    {
        // A new account does not carry its empty columns yet, and login reads one.
        Auth::login($user->refresh(), remember: true);
        $request->session()->regenerate();

        $this->tenant->actAs($user->id);
        ($this->acceptInvites)();
        $this->audit->write('person.signed_in', $user, after: ['way' => $way]);
    }
}
