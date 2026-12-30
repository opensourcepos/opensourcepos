<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Employee;
use App\Models\Stock_location;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;

final class Stock_locationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private $stockLocation;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        session()->set('person_id', 1);

        $this->stockLocation = model(Stock_location::class);
    }

    private function nextSortOrder(): int
    {
        return $this->db->table('stock_locations')->where('deleted', 0)->countAllResults();
    }

    private function insertLocation(string $name, bool $isDefault = false, bool $withPermissions = true): int
    {
        $sortOrder = $this->nextSortOrder();

        $builder = $this->db->table('stock_locations');
        $builder->insert([
            'location_name' => $name,
            'deleted'       => 0,
            'is_default'    => $isDefault ? 1 : 0,
            'sort_order'    => $sortOrder,
        ]);
        $locationId = $this->db->insertID();

        if ($withPermissions) {
            foreach (['items', 'sales', 'receivings'] as $module) {
                $permissionId = $module . '_' . str_replace(' ', '_', $name);

                $this->db->table('permissions')->insert([
                    'permission_id' => $permissionId,
                    'module_id'     => $module,
                    'location_id'   => $locationId,
                ]);

                $this->db->table('grants')->insert([
                    'permission_id' => $permissionId,
                    'person_id'     => 1,
                ]);
            }
        }

        return $locationId;
    }

    public function testGetDefaultLocationId_ReturnsRowMarkedDefaultRegardlessOfSortOrder(): void
    {
        $this->db->table('stock_locations')->update(['is_default' => 0]);

        $this->insertLocation('Alpha');
        $defaultId = $this->insertLocation('Beta', true);

        $result = $this->stockLocation->getDefaultLocationId('items');

        $this->assertSame($defaultId, $result);
    }

    public function testGetDefaultLocationId_FallsBackToLowestSortOrderWhenNoneMarkedDefault(): void
    {
        // Remove the seeded base location so the inserted rows below are the only
        // candidates and are unambiguously ordered by sort_order.
        $this->db->table('permissions')->emptyTable();
        $this->db->table('grants')->emptyTable();
        $this->db->table('stock_locations')->emptyTable();

        $lowestId = $this->insertLocation('Delta');
        $this->insertLocation('Epsilon');
        $this->insertLocation('Gamma');

        $result = $this->stockLocation->getDefaultLocationId('items');

        $this->assertSame($lowestId, $result);
    }

    public function testGetDefaultLocationId_ReturnsNullWhenNoAllowedLocationForModule(): void
    {
        $this->db->table('grants')->emptyTable();
        $this->db->table('permissions')->emptyTable();

        $result = $this->stockLocation->getDefaultLocationId('items');

        $this->assertNull($result);
    }

    public function testSetDefaultLocation_SetsTargetAndClearsOthers(): void
    {
        $firstId = $this->insertLocation('Zeta', true);
        $secondId = $this->insertLocation('Eta');

        $result = $this->stockLocation->setDefaultLocation($secondId);

        $this->assertTrue($result);

        $rows = $this->db->table('stock_locations')->orderBy('location_id')->get()->getResultArray();
        $defaults = array_column($rows, 'is_default', 'location_id');

        $this->assertEquals(0, $defaults[$firstId]);
        $this->assertEquals(1, $defaults[$secondId]);
    }

    public function testSaveSortOrder_AppliesNewOrderExactly(): void
    {
        // saveSortOrder() only reassigns sort_order for the ids passed in, starting
        // the new range at 0 — any pre-existing row left out of the batch would
        // collide with that range, so the batch here is every row in the table.
        $idA = $this->insertLocation('Theta', false, false);
        $idB = $this->insertLocation('Iota', false, false);
        $idC = $this->insertLocation('Kappa', false, false);

        $allIds = array_column($this->db->table('stock_locations')->get()->getResultArray(), 'location_id');
        $ordered = array_values(array_diff($allIds, [$idA, $idB, $idC]));
        array_unshift($ordered, $idC, $idA, $idB);

        $result = $this->stockLocation->saveSortOrder($ordered);

        $this->assertTrue($result);

        $rows = $this->db->table('stock_locations')
            ->whereIn('location_id', [$idA, $idB, $idC])
            ->get()
            ->getResultArray();
        $sortOrders = array_column($rows, 'sort_order', 'location_id');

        $this->assertLessThan($sortOrders[$idA], $sortOrders[$idC]);
        $this->assertLessThan($sortOrders[$idB], $sortOrders[$idA]);
    }

    public function testSaveSortOrder_HandlesCollidingRotationWithoutError(): void
    {
        // A reverse rotation is exactly the case naive sequential UPDATEs would
        // collide on against the unique sort_order index.
        $idA = $this->insertLocation('Lambda', false, false);
        $idB = $this->insertLocation('Mu', false, false);
        $idC = $this->insertLocation('Nu', false, false);

        $allIds = array_column($this->db->table('stock_locations')->get()->getResultArray(), 'location_id');
        $ordered = array_values(array_diff($allIds, [$idA, $idB, $idC]));
        array_unshift($ordered, $idC, $idB, $idA);

        $result = $this->stockLocation->saveSortOrder($ordered);

        $this->assertTrue($result);

        $rows = $this->db->table('stock_locations')
            ->whereIn('location_id', [$idA, $idB, $idC])
            ->get()
            ->getResultArray();
        $sortOrders = array_column($rows, 'sort_order', 'location_id');

        $this->assertLessThan($sortOrders[$idB], $sortOrders[$idC]);
        $this->assertLessThan($sortOrders[$idA], $sortOrders[$idB]);

        $distinctCount = $this->db->table('stock_locations')
            ->distinct()
            ->select('sort_order')
            ->where('deleted', 0)
            ->get()
            ->getNumRows();
        $totalCount = $this->db->table('stock_locations')->where('deleted', 0)->countAllResults();
        $this->assertSame($totalCount, $distinctCount, 'sort_order values must remain unique after rotation');
    }

    public function testDelete_ClearsSortOrder(): void
    {
        $this->insertLocation('Xi', false, false);
        $idB = $this->insertLocation('Omicron', false, false);

        $result = $this->stockLocation->delete($idB);

        $this->assertTrue($result);

        $deletedRow = $this->db->table('stock_locations')->where('location_id', $idB)->get()->getRow();

        $this->assertEquals(1, $deletedRow->deleted);
        $this->assertNull($deletedRow->sort_order);
    }

    public function testDelete_ExcludesLocationFromGetAll(): void
    {
        $idA = $this->insertLocation('Pi', false, false);
        $idB = $this->insertLocation('Rho', false, false);

        $this->stockLocation->delete($idB);

        $remainingIds = array_map(intval(...), array_column($this->stockLocation->getAll()->getResultArray(), 'location_id'));

        $this->assertContains($idA, $remainingIds);
        $this->assertNotContains($idB, $remainingIds);
    }

    public function testDelete_CompactsRemainingSortOrderAndAllowsSubsequentInsert(): void
    {
        $this->insertLocation('Sigma', false, false);
        $idB = $this->insertLocation('Tau', false, false);
        $this->insertLocation('Upsilon', false, false);

        $this->stockLocation->delete($idB);

        $remainingSortOrders = array_column(
            $this->db->table('stock_locations')->where('deleted', 0)->orderBy('sort_order', 'ASC')->get()->getResultArray(),
            'sort_order'
        );
        $this->assertSame(range(0, count($remainingSortOrders) - 1), array_map(intval(...), $remainingSortOrders));

        $locationData = ['location_name' => 'Phi New Location'];

        $this->assertTrue($this->stockLocation->saveValue($locationData, NEW_ENTRY));
        $this->assertNotEmpty($locationData['location_id']);
    }

    public function testDelete_CompactsSortOrderAfterReorderWithoutCollision(): void
    {
        // Reordering first puts the surviving rows' sort_order out of insertion
        // order, so delete()'s compaction must re-derive the dense range from
        // the post-reorder state rather than assuming row N keeps position N.
        $idA = $this->insertLocation('Chi', false, false);
        $idB = $this->insertLocation('Psi', false, false);
        $idC = $this->insertLocation('Omega', false, false);

        // saveSortOrder() requires every active row in the batch (see
        // testSaveSortOrderAppliesNewOrderExactly) or the untouched row collides
        // with the temp range, so include whatever else is already in the table.
        $allIds = array_column($this->db->table('stock_locations')->where('deleted', 0)->get()->getResultArray(), 'location_id');
        $ordered = array_values(array_diff($allIds, [$idA, $idB, $idC]));
        array_unshift($ordered, $idC, $idA, $idB);

        $this->stockLocation->saveSortOrder($ordered);
        $result = $this->stockLocation->delete($idA);

        $this->assertTrue($result);

        $remainingRows = $this->db->table('stock_locations')
            ->where('deleted', 0)
            ->orderBy('sort_order', 'ASC')
            ->get()
            ->getResultArray();
        $remainingIds = array_map(intval(...), array_column($remainingRows, 'location_id'));
        $remainingSortOrders = array_map(intval(...), array_column($remainingRows, 'sort_order'));

        $this->assertNotContains($idA, $remainingIds);
        $this->assertSame([$idC, $idB], array_values(array_intersect($remainingIds, [$idC, $idB])));
        $this->assertSame(range(0, count($remainingSortOrders) - 1), $remainingSortOrders);

        $distinctCount = $this->db->table('stock_locations')
            ->distinct()
            ->select('sort_order')
            ->where('deleted', 0)
            ->get()
            ->getNumRows();
        $this->assertSame(count($remainingSortOrders), $distinctCount, 'sort_order values must remain unique after delete compaction');
    }

    public function testSaveValue_NewInsertAssignsNextSortOrder(): void
    {
        $countBefore = $this->db->table('stock_locations')->where('deleted', 0)->countAllResults();

        $locationData = ['location_name' => 'Sigma New Location'];

        $this->assertTrue($this->stockLocation->saveValue($locationData, NEW_ENTRY));
        $this->assertNotEmpty($locationData['location_id']);

        $savedRow = $this->db->table('stock_locations')
            ->where('location_id', $locationData['location_id'])
            ->get()
            ->getRow();

        $this->assertSame($countBefore, (int) $savedRow->sort_order);
    }

    /**
     * @param string[] $permissionIds
     */
    private function ensureModulePermissions(array $permissionIds): void
    {
        // Earlier tests in this class empty the permissions table; restore the module rows the grants below need.
        foreach ($permissionIds as $permissionId) {
            if ($this->db->table('permissions')->where('permission_id', $permissionId)->countAllResults() === 0) {
                $this->db->table('permissions')->insert(['permission_id' => $permissionId, 'module_id' => $permissionId]);
            }
        }
    }

    public function testSaveValue_NewLocationDoesNotGrantEmployeesWithoutModule(): void
    {
        $this->ensureModulePermissions(['home', 'customers', 'items', 'sales', 'receivings']);
        $employee = model(Employee::class);
        $holderId = $this->createEmployee(grants: [
            ['permission_id' => 'items', 'menu_group' => 'home'],
            ['permission_id' => 'sales', 'menu_group' => 'home'],
            ['permission_id' => 'receivings', 'menu_group' => 'home'],
        ]);
        $personId = $this->createEmployee(grants: [
            ['permission_id' => 'home', 'menu_group' => 'home'],
            ['permission_id' => 'customers', 'menu_group' => 'home'],
        ]);

        $first  = ['location_name' => 'Autogrant One'];
        $second = ['location_name' => 'Autogrant Two'];
        $this->assertTrue($this->stockLocation->saveValue($first, NEW_ENTRY));
        $this->assertTrue($this->stockLocation->saveValue($second, NEW_ENTRY));

        foreach (['items', 'sales', 'receivings'] as $module) {
            $this->assertFalse($employee->has_grant($module . '_Autogrant_One', $personId));
            $this->assertFalse($employee->has_grant($module . '_Autogrant_Two', $personId));
            $this->assertFalse($employee->has_module_grant($module, $personId), "$module must stay locked");
            $this->assertTrue($employee->has_grant($module . '_Autogrant_Two', $holderId), 'module holders still get the new location');
        }
    }

    public function testSaveValue_RenameKeepsOnlyExistingGrantHolders(): void
    {
        $this->ensureModulePermissions(['home', 'items']);
        $employee   = model(Employee::class);
        $locationId = $this->insertLocation('Rename Before');
        $personId   = $this->createEmployee(grants: [
            ['permission_id' => 'home', 'menu_group' => 'home'],
            ['permission_id' => 'items', 'menu_group' => 'home'],
        ]);

        $locationData = ['location_name' => 'Rename After'];
        $this->assertTrue($this->stockLocation->saveValue($locationData, $locationId));

        foreach (['items', 'sales', 'receivings'] as $module) {
            $this->assertTrue($employee->has_grant($module . '_Rename_After', 1), 'previous holder keeps access');
            $this->assertFalse($employee->has_grant($module . '_Rename_After', $personId), 'rename must not grant new employees');
        }
    }
}
