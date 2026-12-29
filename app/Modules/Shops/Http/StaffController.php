<?php

namespace App\Modules\Shops\Http;

use App\Http\Controllers\Controller;
use App\Modules\Shops\Actions\ChangeStaffAccess;
use App\Modules\Shops\Actions\InviteStaff;
use App\Modules\Shops\Actions\RemoveStaff;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class StaffController extends Controller
{
    public function index(): Response
    {
        $given = Permission::thatCanBeGiven();

        return Inertia::render('shops/staff', [
            'permissions' => array_map(fn (Permission $p) => $p->value, $given),
            'roles' => array_map(fn (Role $r) => [
                'value' => $r->value,
                'on' => array_values(array_map(fn (Permission $p) => $p->value, array_filter($given, $r->allows(...)))),
            ], Role::forStaff()),
            'people' => Member::query()->with('adjustments')->where('status', '<>', 'removed')
                ->orderByRaw("role = 'owner' desc")->orderBy('id')->get()
                ->map(fn (Member $m) => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'phone' => Phone::local($m->phone),
                    'role' => $m->role->value,
                    'status' => $m->status,
                    'on' => array_values(array_map(fn (Permission $p) => $p->value, array_filter(
                        $given,
                        fn (Permission $p) => $m->role === Role::Owner
                            || ($m->adjustments->firstWhere('permission', $p)->allowed ?? $m->role->allows($p)),
                    ))),
                ]),
            'history' => DB::table('audit_entries as a')
                ->leftJoin('shop_members as s', fn ($join) => $join->on('s.id', '=', 'a.subject_id')->where('a.subject_type', 'shop_members'))
                ->leftJoin('shop_members as w', fn ($join) => $join->on('w.user_id', '=', 'a.user_id')->on('w.shop_id', '=', 'a.shop_id'))
                ->where('a.action', 'like', 'staff.%')
                ->orderByDesc('a.id')->limit(10)
                ->get(['a.id', 'a.action', 'a.created_at as at', 's.name as who', 'w.name as by', 'w.role as by_role']),
        ]);
    }

    public function invite(Request $request, Shop $shop, InviteStaff $invite): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:30'],
            'role' => ['required', Rule::in(array_column(Role::forStaff(), 'value'))],
        ]);

        $phone = Phone::normalise($data['phone'])
            ?? throw ValidationException::withMessages(['phone' => __('auth.phone_wrong')]);

        $invite($data['name'], $phone, Role::from($data['role']));

        return back()->with('note', __('staff.invited', ['name' => $data['name']]));
    }

    public function change(Request $request, Shop $shop, int $member, ChangeStaffAccess $change): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(array_column(Role::forStaff(), 'value'))],
            'on' => ['present', 'array', 'max:40'],
            'on.*' => ['string', Rule::in(array_column(Permission::thatCanBeGiven(), 'value'))],
        ]);

        $change($this->find($member), Role::from($data['role']), array_values($data['on']));

        return back();
    }

    public function remove(Shop $shop, int $member, RemoveStaff $remove): RedirectResponse
    {
        $person = $this->find($member);
        $remove($person);

        return back()->with('note', __('staff.removed', ['name' => $person->name]));
    }

    private function find(int $id): Member
    {
        return Member::query()->with('adjustments')->where('status', '<>', 'removed')->findOrFail($id);
    }
}
