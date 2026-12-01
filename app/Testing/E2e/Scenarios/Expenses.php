<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\Outlet;
use App\Models\Profit;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OperatingExpenseService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Carbon;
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

            // For the profit report, on an own outlet: a sale with 15.000 profit on the 10th of last month, plus 4.000
            // and 1.000 of expenses that day, the 1.000 cancelled today. `viewer` has profits-access only.
            'expenses.seed-report' => function (): array {
                return DB::transaction(function () {
                    $suffix = Str::upper(Str::random(5));
                    $outlet = self::outlet("EXP-{$suffix}", "Outlet Laba {$suffix}");
                    $manager = self::user("Laba {$suffix}", 'net-'.Str::lower($suffix).'@e2e.test', $outlet);
                    $manager->syncRoles(['manager']);
                    $viewer = self::user("Pemirsa {$suffix}", 'net-view-'.Str::lower($suffix).'@e2e.test', $outlet);
                    $viewer->givePermissionTo('profits-access');

                    $service = app(OperatingExpenseService::class);
                    $day = Carbon::parse($service->today())->startOfMonth()->subMonth()->addDays(9)->toDateString();
                    $sale = new Transaction([
                        'cashier_id' => $manager->id, 'warehouse_id' => $outlet->warehouses()->firstOrFail()->getKey(),
                        'invoice' => "EXP{$suffix}-A1", 'cash' => 40000, 'change' => 0, 'discount' => 0,
                        'shipping_cost' => 0, 'grand_total' => 40000, 'payment_method' => 'cash',
                        'payment_status' => 'paid', 'tax_rate' => 0, 'tax_total' => 0,
                    ]);
                    $sale->forceFill(['created_at' => "{$day} 10:00:00", 'updated_at' => "{$day} 10:00:00"])->save();
                    Profit::create(['transaction_id' => $sale->id, 'total' => 15000]);

                    $record = fn (int $amount) => $service->record([
                        'outlet_id' => $outlet->id, 'category' => 'utilities', 'expense_date' => $day,
                        'amount' => $amount, 'note' => null, 'client_key' => (string) Str::uuid(),
                    ], $manager);
                    $record(4000);
                    $service->voidExpense($record(1000), $manager, 'Salah input');

                    return [
                        'email' => $manager->email,
                        'viewer_email' => $viewer->email,
                        'date' => $day,
                        'month' => substr($day, 0, 7),
                        'today' => $service->today(),
                    ];
                });
            },

            // A manager with one outlet of their own, plus one expense in a second outlet the manager can't
            // reach. Returns the login, both outlet names, that expense's note and the date window.
            'expenses.setup' => function (array $options): array {
                return DB::transaction(function () {
                    $suffix = Str::upper(Str::random(5));
                    $own = self::outlet("EXP-{$suffix}", "Outlet Biaya {$suffix}");
                    $other = self::outlet("EXP-{$suffix}-B", "Outlet Biaya Lain {$suffix}");

                    $user = self::user("Biaya {$suffix}", 'expenses-'.Str::lower($suffix).'@e2e.test', $own);
                    $user->syncRoles(['manager']);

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

    /** An outlet with one warehouse. "EXP" sorts after "E2E", so the shared outlet stays the first one for everyone else. */
    private static function outlet(string $code, string $name): Outlet
    {
        $outlet = Outlet::create(['code' => $code, 'name' => $name, 'is_active' => true, 'is_sales_enabled' => true]);
        Warehouse::create([
            'code' => "WH-{$code}", 'name' => "Gudang {$name}",
            'type' => 'branch', 'is_active' => true, 'sort_order' => 1, 'outlet_id' => $outlet->id,
        ]);

        return $outlet;
    }

    /** A verified login attached to that outlet only; the caller gives it a role or permission. */
    private static function user(string $name, string $email, Outlet $outlet): User
    {
        $user = User::create([
            'name' => $name, 'email' => $email, 'password' => Hash::make(E2eSeeder::PASSWORD),
            'completed_tours' => TourController::TOURS, // else a tour overlay blocks clicks
        ]);
        $user->markEmailAsVerified();
        $user->outlets()->sync([$outlet->id => ['is_default' => true]]);

        return $user;
    }
}
