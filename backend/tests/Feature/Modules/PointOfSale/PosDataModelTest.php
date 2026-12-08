<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Enums\PrintProfile;
use App\Modules\PointOfSale\Enums\RegisterStatus;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Modèle de données des points de vente (V2-H02, D-22) : règles imposées par la base. */
class PosDataModelTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create();
    }

    private function outlet(string $code = 'PDV-0001', ?User $admin = null): PosOutlet
    {
        return PosOutlet::create([
            'code' => $code,
            'name' => 'Point de vente '.$code,
            'admin_user_id' => $admin?->id,
            'created_by' => $this->superAdmin->id,
        ]);
    }

    public function test_an_outlet_is_created_inactive_in_htg(): void
    {
        $outlet = $this->outlet()->fresh();

        $this->assertSame(OutletStatus::Inactive, $outlet->status);
        $this->assertFalse($outlet->status->acceptsOperations());
        $this->assertSame('HTG', $outlet->currency);
        $this->assertNull($outlet->admin_user_id);
        $this->assertNull($outlet->house_user_id);
    }

    public function test_an_outlet_code_is_unique(): void
    {
        $this->outlet('PDV-0001');

        $this->expectException(QueryException::class);
        $this->outlet('PDV-0001');
    }

    public function test_an_admin_can_manage_several_outlets_but_an_outlet_has_one_admin(): void
    {
        $admin = User::factory()->create();
        $first = $this->outlet('PDV-0001', $admin);
        $second = $this->outlet('PDV-0002', $admin);

        $this->assertTrue($first->admin->is($admin));
        $this->assertTrue($second->admin->is($admin));
        $this->assertSame(2, PosOutlet::where('admin_user_id', $admin->id)->count());
    }

    public function test_a_register_belongs_to_one_outlet_with_safe_defaults(): void
    {
        $outlet = $this->outlet();
        $register = PosRegister::create(['outlet_id' => $outlet->id, 'code' => 'C1', 'name' => 'Caisse 1'])->fresh();

        $this->assertSame(RegisterStatus::Inactive, $register->status);
        $this->assertSame(PrintProfile::Desktop80, $register->print_profile);
        $this->assertTrue($register->outlet->is($outlet));
        $this->assertCount(1, $outlet->registers);
    }

    public function test_register_codes_are_unique_within_an_outlet_only(): void
    {
        $first = $this->outlet('PDV-0001');
        $second = $this->outlet('PDV-0002');
        PosRegister::create(['outlet_id' => $first->id, 'code' => 'C1', 'name' => 'Caisse 1']);

        // Même code dans un autre PDV : accepté.
        PosRegister::create(['outlet_id' => $second->id, 'code' => 'C1', 'name' => 'Caisse 1']);
        $this->assertSame(2, PosRegister::where('code', 'C1')->count());

        $this->expectException(QueryException::class);
        PosRegister::create(['outlet_id' => $first->id, 'code' => 'C1', 'name' => 'Doublon']);
    }

    public function test_a_cashier_belongs_to_a_single_outlet(): void
    {
        $cashier = User::factory()->create();
        $first = $this->outlet('PDV-0001');
        $second = $this->outlet('PDV-0002');

        $staff = PosStaff::create(['user_id' => $cashier->id, 'outlet_id' => $first->id, 'created_by' => $this->superAdmin->id])->fresh();
        $this->assertSame(StaffStatus::Active, $staff->status);
        $this->assertTrue($staff->outlet->is($first));

        $this->expectException(QueryException::class);
        PosStaff::create(['user_id' => $cashier->id, 'outlet_id' => $second->id, 'created_by' => $this->superAdmin->id]);
    }

    public function test_a_cashier_cannot_be_assigned_twice_to_the_same_register(): void
    {
        $cashier = User::factory()->create();
        $outlet = $this->outlet();
        $register = PosRegister::create(['outlet_id' => $outlet->id, 'code' => 'C1', 'name' => 'Caisse 1']);

        $assignment = PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $this->superAdmin->id]);
        $this->assertTrue($assignment->register->is($register));
        $this->assertCount(1, $register->assignments);

        $this->expectException(QueryException::class);
        PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $this->superAdmin->id]);
    }

    public function test_an_outlet_with_registers_cannot_be_deleted(): void
    {
        $outlet = $this->outlet();
        PosRegister::create(['outlet_id' => $outlet->id, 'code' => 'C1', 'name' => 'Caisse 1']);

        // Historique protégé : restrictOnDelete, jamais de suppression en cascade.
        $this->expectException(QueryException::class);
        $outlet->delete();
    }
}
