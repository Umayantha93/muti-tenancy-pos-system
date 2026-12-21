<?php

namespace App\Http\Controllers;

use App\Models\Feature;
use App\Models\User;
use App\Services\ImprovmxMailService;
use App\Support\BusinessTypes;
use App\Support\SalesRefTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class TenantStaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(User::where('tenant_id', $request->user()->tenant_id)->whereIn('role', ['staff', 'sales_ref'])->with(['permissions', 'employee', 'homeBranch'])->get());
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->input('employee_id') === '' || $request->input('employee_id') === '0') {
            $request->merge(['employee_id' => null]);
        }
        if ($request->input('home_branch_id') === '' || $request->input('home_branch_id') === '0') {
            $request->merge(['home_branch_id' => null]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'min:8'],
            'role' => ['nullable', Rule::in(['staff', 'sales_ref'])],
            'employee_id' => ['nullable', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'home_branch_id' => ['nullable', Rule::exists('branches', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'preset' => ['nullable', Rule::in(['custom', 'shop_floor'])],
        ]);
        $role = $data['role'] ?? 'staff';
        if ($role === 'sales_ref') {
            $type = \App\Support\BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
            abort_unless($type === \App\Support\BusinessTypes::WHOLESALE, 422, 'Sales refs are for wholesale companies.');
            abort_if(empty($data['phone']), 422, 'A sales ref needs a phone number.');
        }
        abort_if(
            ! empty($data['employee_id']) && User::where('employee_id', $data['employee_id'])->exists(),
            422,
            'That team member already has a staff login.',
        );
        $user = User::create([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'tenant_id' => $request->user()->tenant_id,
            'employee_id' => $data['employee_id'] ?? null,
            'home_branch_id' => $data['home_branch_id'] ?? null,
            'role' => $role,
            'status' => 'active',
        ]);
        if ($role === 'sales_ref') {
            SalesRefTeam::ensure($user);
        }
        if ($role === 'sales_ref' || ($data['preset'] ?? 'custom') === 'shop_floor') {
            $keys = $role === 'sales_ref' ? ['billing', 'parts_inventory', 'customers'] : ['billing', 'parts_inventory'];
            $enabled = $request->user()->tenant->features()
                ->wherePivot('is_enabled', true)
                ->whereIn('features.key', $keys)
                ->get();
            $user->permissions()->sync($enabled->mapWithKeys(fn (Feature $feature) => [
                $feature->id => ['can_access' => true],
            ]));
        }

        $tenant = $request->user()->tenant;
        $emailed = app(ImprovmxMailService::class)->sendTenantWelcomeSafely(
            $user->email,
            $user->name,
            $tenant->business_name,
            $user->email,
            $data['password'],
        );
        $user->setAttribute('welcome_email_sent', $emailed);

        return response()->json($user->load(['permissions', 'employee']), 201);
    }

    public function permissions(Request $request, User $user): JsonResponse
    {
        $this->ownedStaff($request, $user);
        return response()->json([
            'available' => $request->user()->tenant->features()
                ->wherePivot('is_enabled', true)
                ->orderBy('features.sort_order')
                ->orderBy('features.name')
                ->get()
                ->map(function (Feature $feature) {
                    $feature->setAttribute('parent', BusinessTypes::parentKey($feature->key));

                    return $feature;
                }),
            'permissions' => $user->permissions,
        ]);
    }

    public function updatePermissions(Request $request, User $user): JsonResponse
    {
        $this->ownedStaff($request, $user);
        $data = $request->validate(['permissions' => ['required', 'array'], 'permissions.*' => ['boolean']]);
        $permissions = $data['permissions'];
        foreach (BusinessTypes::nestedUnder() as $child => $parent) {
            if (empty($permissions[$parent])) {
                $permissions[$child] = false;
            }
        }
        $enabled = $request->user()->tenant->features()->wherePivot('is_enabled', true)->whereIn('features.key', array_keys($permissions))->get();
        $user->permissions()->sync($enabled->mapWithKeys(fn (Feature $feature) => [
            $feature->id => ['can_access' => (bool) ($permissions[$feature->key] ?? false)],
        ]));

        return $this->permissions($request, $user);
    }

    public function deactivate(Request $request, User $user): JsonResponse
    {
        $this->ownedStaff($request, $user);
        $user->update(['status' => 'inactive']);
        $user->tokens()->delete();

        return response()->json($user->refresh());
    }

    public function activate(Request $request, User $user): JsonResponse
    {
        $this->ownedStaff($request, $user);
        $user->update(['status' => 'active']);

        return response()->json($user->refresh());
    }

    private function ownedStaff(Request $request, User $user): void
    {
        abort_unless($user->tenant_id === $request->user()->tenant_id && in_array($user->role, ['staff', 'sales_ref'], true), 404);
    }
}
