<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\Outlet;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OperatingExpenseService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Daily operating expenses (e2e folder 100); its own outlets and user, so month totals are exact. */
class Expenses
{
    /**
     * @return array<string, \Closure(array<string, string>): mixed>
     */
    public static function registry(): array
    {
        return [
            // One expense dated today in the outlet of --arg=email, recorded by that user. --arg=amount (150000).
            'expenses.record' => function (array $options): array {
                $user = User::where('email', $options['email'])->firstOrFail();
                $service = app(OperatingExpenseService::class);
                $note = 'Biaya '.Str::lower(Str::random(8));
                $expense = $service->record([
                    'outlet_id' => $user->outlets()->firstOrFail()->getKey(), 'category' => 'fuel', 'expense_date' => $service->today(),
                    'amount' => (int) ($options['amount'] ?? 150000), 'note' => $note, 'client_key' => (string) Str::uuid(),
                ], $user);

                return ['id' => $expense->id, 'note' => $note, 'name' => $user->name];
            },

            // A manager with one outlet of their own, plus one expense in a second outlet the manager can't
            // reach. Returns the login, both outlet names, that expense's note and the date window.
            'expenses.setup' => function (array $options): array {
                return DB::transaction(function () {
                    $suffix = Str::upper(Str::random(5));
                    // "EXP" sorts after "E2E", so the shared outlet stays the first one for everyone else.
                    $outlet = function (string $code, string $name): Outlet {
                        $outlet = Outlet::create([
                            'code' => $code, 'name' => $name, 'is_active' => true, 'is_sales_enabled' => true,
                        ]);
                        Warehouse::create([
                            'code' => "WH-{$code}", 'name' => "Gudang {$name}",
                            'type' => 'branch', 'is_active' => true, 'sort_order' => 1, 'outlet_id' => $outlet->id,
                        ]);

                        return $outlet;
                    };
                    $own = $outlet("EXP-{$suffix}", "Outlet Biaya {$suffix}");
                    $other = $outlet("EXP-{$suffix}-B", "Outlet Biaya Lain {$suffix}");

                    $user = User::create([
                        'name' => "Biaya {$suffix}",
                        'email' => 'expenses-'.Str::lower($suffix).'@e2e.test',
                        'password' => Hash::make(E2eSeeder::PASSWORD),
                        'completed_tours' => TourController::TOURS, // else a tour overlay blocks clicks
                    ]);
                    $user->markEmailAsVerified();
                    $user->syncRoles(['manager']);
                    $user->outlets()->sync([$own->id => ['is_default' => true]]);

                    $service = app(OperatingExpenseService::class);
                    $otherNote = "Biaya outlet lain {$suffix}";
                    $service->record([
                        'outlet_id' => $other->id, 'category' => 'fuel', 'expense_date' => $service->today(),
                        'amount' => 90000, 'note' => $otherNote, 'client_key' => (string) Str::uuid(),
                    ], $user);

                    return [
                        'email' => $user->email,
                        'outlet' => $own->name,
                        'other_outlet' => $other->name,
                        'other_note' => $otherNote,
                        'today' => $service->today(),
                        'min_date' => $service->minDate(),
                    ];
                });
            },
        ];
    }
}
