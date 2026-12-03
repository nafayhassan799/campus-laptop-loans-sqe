<?php

namespace Tests\team\WhiteBox;

use App\Events\CheckoutableCheckedOut;
use App\Exceptions\CheckoutNotAllowed;
use App\Models\Asset;
use App\Models\CheckoutAcceptance;
use App\Models\Company;
use App\Models\LicenseSeat;
use App\Models\Location;
use App\Models\Statuslabel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Closes the statement and branch gaps that the original suite left in
 * Asset::checkOut() and the API checkout/check-in controller methods.
 *
 * Some defensive branches are only reachable when another request changes
 * the row between validation and the locked re-read. Those races are made
 * deterministic with a one-shot Gate::before hook that runs inside the
 * controller's own authorize() call, before the code under test reads the row.
 */
class LoanBranchCoverageTest extends TestCase
{
    public function test_model_refuses_to_check_an_asset_out_to_itself(): void
    {
        $asset = Asset::factory()->create();

        $this->expectException(CheckoutNotAllowed::class);

        try {
            $asset->checkOut($asset);
        } finally {
            $this->assertNull($asset->fresh()->assigned_to);
            $this->assertSame(0, (int) $asset->fresh()->checkout_counter);
        }
    }

    public function test_model_checkout_to_a_location_uses_that_location_and_a_numeric_operator(): void
    {
        $operator = User::factory()->create();
        $room = Location::factory()->create();
        $asset = Asset::factory()->create(['location_id' => null]);
        Event::fake([CheckoutableCheckedOut::class]);

        $this->assertTrue($asset->checkOut($room, $operator->id, null, null, 'Lab shelf'));

        $stored = $asset->fresh();
        $this->assertSame($room->id, $stored->assigned_to);
        $this->assertSame(Location::class, $stored->assigned_type);
        $this->assertSame($room->id, $stored->location_id);
        $this->assertSame(1, (int) $stored->checkout_counter);
        Event::assertDispatched(CheckoutableCheckedOut::class, fn (CheckoutableCheckedOut $event): bool => $event->checkedOutBy?->is($operator) === true);
    }

    public function test_model_checkout_reports_a_failed_save_without_an_event(): void
    {
        $borrower = User::factory()->create();
        $asset = Asset::factory()->create(['name' => 'Campus laptop']);
        Asset::saving(fn (): bool => false);
        Event::fake([CheckoutableCheckedOut::class]);

        $this->assertFalse($asset->checkOut($borrower, null, null, null, null, 'Campus laptop'));

        $this->assertNull($asset->fresh()->assigned_to);
        $this->assertSame(0, (int) $asset->fresh()->checkout_counter);
        Event::assertNotDispatched(CheckoutableCheckedOut::class);
    }

    public function test_api_checkout_to_a_location_sets_status_and_requestable(): void
    {
        $room = Location::factory()->create();
        $status = Statuslabel::factory()->rtd()->create();
        $asset = Asset::factory()->create(['requestable' => false]);
        $this->actingAsForApi(User::factory()->checkoutAssets()->create());

        $this->postJson(route('api.asset.checkout', $asset), [
            'checkout_to_type' => 'location',
            'assigned_location' => $room->id,
            'status_id' => $status->id,
            'requestable' => true,
        ])->assertOk()->assertJsonPath('status', 'success');

        $stored = $asset->fresh();
        $this->assertSame($room->id, $stored->assigned_to);
        $this->assertSame(Location::class, $stored->assigned_type);
        $this->assertSame($room->id, $stored->location_id);
        $this->assertSame($status->id, $stored->status_id);
        $this->assertTrue((bool) $stored->requestable);
    }

    public static function assetTargetLocations(): array
    {
        return ['target has a current location' => [true], 'target falls back to its home location' => [false]];
    }

    #[DataProvider('assetTargetLocations')]
    public function test_api_checkout_to_another_asset_takes_that_asset_location(bool $targetHasLocation): void
    {
        $current = Location::factory()->create();
        $home = Location::factory()->create();
        $dock = Asset::factory()->create([
            'location_id' => $targetHasLocation ? $current->id : null,
            'rtd_location_id' => $home->id,
        ]);
        $asset = Asset::factory()->create();
        $this->actingAsForApi(User::factory()->checkoutAssets()->create());

        $this->postJson(route('api.asset.checkout', $asset), [
            'checkout_to_type' => 'asset',
            'assigned_asset' => $dock->id,
        ])->assertOk()->assertJsonPath('status', 'success');

        $stored = $asset->fresh();
        $this->assertSame($dock->id, $stored->assigned_to);
        $this->assertSame(Asset::class, $stored->assigned_type);
        $this->assertSame($targetHasLocation ? $current->id : $home->id, $stored->location_id);
    }

    public static function borrowerLocations(): array
    {
        return ['borrower has a location' => [true], 'borrower has no location' => [false]];
    }

    #[DataProvider('borrowerLocations')]
    public function test_api_checkout_to_a_user_takes_the_borrower_location_when_there_is_one(bool $borrowerHasLocation): void
    {
        $dorm = Location::factory()->create();
        $borrower = User::factory()->create(['location_id' => $borrowerHasLocation ? $dorm->id : null]);
        $asset = Asset::factory()->create(['location_id' => null]);
        $this->actingAsForApi(User::factory()->checkoutAssets()->create());

        $this->postJson(route('api.asset.checkout', $asset), [
            'checkout_to_type' => 'user',
            'assigned_user' => $borrower->id,
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->assertSame($borrower->id, $asset->fresh()->assigned_to);
        $this->assertSame($borrowerHasLocation ? $dorm->id : null, $asset->fresh()->location_id);
    }

    public static function vanishingTargets(): array
    {
        return [
            'user soft-deleted' => ['user', false],
            'user removed' => ['user', true],
            'asset soft-deleted' => ['asset', false],
            'asset removed' => ['asset', true],
            'location soft-deleted' => ['location', false],
            'location removed' => ['location', true],
        ];
    }

    #[DataProvider('vanishingTargets')]
    public function test_api_checkout_rejects_a_target_deleted_after_validation(string $type, bool $removed): void
    {
        $target = match ($type) {
            'user' => User::factory()->create(),
            'asset' => Asset::factory()->create(),
            'location' => Location::factory()->create(),
        };
        $asset = Asset::factory()->create(['name' => 'Campus laptop']);
        $this->actingAsForApi(User::factory()->checkoutAssets()->create());
        $this->beforeFirstAbilityCheck('checkout', function () use ($target, $removed): void {
            $removed ? $target->forceDelete() : $target->delete();
        });

        $this->postJson(route('api.asset.checkout', $asset), [
            'checkout_to_type' => $type,
            'assigned_'.$type => $target->id,
        ])->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('payload.target_type', $type)
            ->assertJsonPath('messages', 'Checkout target for asset '.$asset->asset_tag.' is invalid - '.$type.' does not exist.');

        $this->assertNull($asset->fresh()->assigned_to);
        $this->assertSame(0, (int) $asset->fresh()->checkout_counter);
        $this->assertSame(0, $asset->assetlog()->where('action_type', 'checkout')->count());
    }

    public function test_api_checkout_rejects_a_borrower_from_another_company(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        [$lab, $otherCampus] = Company::factory()->count(2)->create();
        $asset = Asset::factory()->create(['company_id' => $lab->id]);
        $borrower = User::factory()->forCompany($otherCampus)->create();
        $this->actingAsForApi(User::factory()->checkoutAssets()->forCompany($lab)->create());

        $this->postJson(route('api.asset.checkout', $asset), [
            'checkout_to_type' => 'user',
            'assigned_user' => $borrower->id,
        ])->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('messages', trans('general.error_user_company'));

        $this->assertNull($asset->fresh()->assigned_to);
        $this->assertSame(0, $asset->assetlog()->where('action_type', 'checkout')->count());
    }

    public function test_api_checkout_loses_a_race_to_a_simultaneous_loan(): void
    {
        $borrower = User::factory()->create();
        $rival = User::factory()->create();
        $asset = Asset::factory()->create();
        $this->actingAsForApi(User::factory()->checkoutAssets()->create());
        $this->beforeFirstAbilityCheck('checkout', function () use ($asset, $rival): void {
            DB::table('assets')->where('id', $asset->id)
                ->update(['assigned_to' => $rival->id, 'assigned_type' => User::class]);
        }, onInstance: true);

        $this->postJson(route('api.asset.checkout', $asset), [
            'checkout_to_type' => 'user',
            'assigned_user' => $borrower->id,
        ])->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('messages', trans('admin/hardware/message.checkout.error'));

        $this->assertSame($rival->id, $asset->fresh()->assigned_to);
        $this->assertSame(0, (int) $asset->fresh()->checkout_counter);
        $this->assertSame(0, $asset->assetlog()->where('action_type', 'checkout')->count());
    }

    public function test_api_checkin_applies_return_details_and_releases_seats_and_acceptances(): void
    {
        $borrower = User::factory()->create();
        $returnDesk = Location::factory()->create();
        $status = Statuslabel::factory()->rtd()->create();
        $asset = Asset::factory()->create([
            'name' => 'Loaned laptop',
            'assigned_to' => $borrower->id,
            'assigned_type' => User::class,
        ]);
        $seat = LicenseSeat::factory()->assignedToAsset($asset)->create(['assigned_to' => $borrower->id]);
        $acceptance = CheckoutAcceptance::factory()->pending()->withoutActionLog()->create([
            'checkoutable_id' => $asset->id,
            'assigned_to_id' => $borrower->id,
        ]);
        $this->actingAsForApi(User::factory()->checkinAssets()->create());

        $this->postJson(route('api.asset.checkin', $asset), [
            'name' => 'Returned laptop',
            'location_id' => $returnDesk->id,
            'update_default_location' => true,
            'status_id' => $status->id,
            'checkin_at' => '2025-01-10',
        ])->assertOk()->assertJsonPath('status', 'success');

        $stored = $asset->fresh();
        $this->assertNull($stored->assigned_to);
        $this->assertSame('Returned laptop', $stored->name);
        $this->assertSame($returnDesk->id, $stored->location_id);
        $this->assertSame($returnDesk->id, $stored->rtd_location_id);
        $this->assertSame($status->id, $stored->status_id);
        $this->assertNull($seat->fresh()->assigned_to);
        $this->assertNull(CheckoutAcceptance::find($acceptance->id));
        $return = $asset->assetlog()->where('action_type', 'checkin from')->sole();
        $this->assertStringStartsWith('2025-01-10', (string) $return->action_date);
    }

    public function test_api_checkin_can_clear_the_asset_name(): void
    {
        $borrower = User::factory()->create();
        $asset = Asset::factory()->create([
            'name' => 'Loaned laptop',
            'assigned_to' => $borrower->id,
            'assigned_type' => User::class,
        ]);
        $this->actingAsForApi(User::factory()->checkinAssets()->create());

        $this->postJson(route('api.asset.checkin', $asset), ['clear_name' => '1'])
            ->assertOk()->assertJsonPath('status', 'success');

        $this->assertNull($asset->fresh()->name);
        $this->assertNull($asset->fresh()->assigned_to);
    }

    public function test_api_checkin_of_an_asset_deleted_during_the_request_records_nothing(): void
    {
        $borrower = User::factory()->create();
        $asset = Asset::factory()->create(['assigned_to' => $borrower->id, 'assigned_type' => User::class]);
        $this->actingAsForApi(User::factory()->checkinAssets()->create());
        $this->beforeFirstAbilityCheck('checkin', function () use ($asset): void {
            DB::table('assets')->where('id', $asset->id)->update(['deleted_at' => now()]);
        }, onInstance: true);

        $this->postJson(route('api.asset.checkin', $asset))
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('messages', trans('admin/hardware/message.checkin.already_checked_in'));

        $this->assertSame($borrower->id, Asset::withTrashed()->find($asset->id)->assigned_to);
        $this->assertSame(0, $asset->assetlog()->where('action_type', 'checkin from')->count());
    }

    public function test_api_checkin_reports_a_failed_save_and_keeps_the_loan(): void
    {
        $borrower = User::factory()->create();
        $asset = Asset::factory()->create(['assigned_to' => $borrower->id, 'assigned_type' => User::class]);
        $this->actingAsForApi(User::factory()->checkinAssets()->create());
        Asset::saving(fn (): bool => false);

        $this->postJson(route('api.asset.checkin', $asset))
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('messages', trans('admin/hardware/message.checkin.error'));

        $this->assertSame($borrower->id, $asset->fresh()->assigned_to);
        $this->assertSame(0, $asset->assetlog()->where('action_type', 'checkin from')->count());
    }

    /**
     * Runs $change once, the first time the controller authorizes $ability.
     * With $onInstance the hook waits for the asset-instance check instead of
     * the class-level one, so it fires after the controller loaded the asset.
     */
    private function beforeFirstAbilityCheck(string $ability, callable $change, bool $onInstance = false): void
    {
        $fired = false;
        Gate::before(function ($user, string $checked, array $arguments) use ($ability, $change, $onInstance, &$fired): ?bool {
            $isInstance = ($arguments[0] ?? null) instanceof Asset;
            if (! $fired && $checked === $ability && $isInstance === $onInstance) {
                $fired = true;
                $change();
            }

            return null;
        });
    }
}
