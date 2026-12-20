<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Models\Employee;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Controllers\stdClass;

final class EmployeesControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private string|bool $priorDisallowGrantChange;

    protected function setUp(): void
    {
        // Reset the test database to a known clean schema on the first test in
        // this class so stale employees from prior runs (whose usernames are
        // unique-key bound and whose grant sets leak into these assertions)
        // cannot contaminate the assertions below.
        $this->resetDatabaseOnce();

        parent::setUp();
        // Reset any stale transaction state left on the shared in-process DB
        // connection by a previous test (e.g. a failed transaction rollback in
        // strict mode sets transStatus=false and poisons save_employee here).
        $this->db->resetTransStatus();
        $this->priorDisallowGrantChange = getenv('DISALLOW_GRANT_CHANGE');
        putenv('DISALLOW_GRANT_CHANGE=false');
    }

    protected function tearDown(): void
    {
        if ($this->priorDisallowGrantChange === false) {
            putenv('DISALLOW_GRANT_CHANGE');
        } else {
            putenv('DISALLOW_GRANT_CHANGE=' . $this->priorDisallowGrantChange);
        }
        parent::tearDown();
    }

    protected function createNonAdminEmployee(): int
    {
        return $this->createEmployee(
            first_name:   'NonAdmin',
            last_name:    'User',
            email:        'nonadmin' . uniqid() . '@test.com',
            username:     'nonadmin_' . uniqid(),
            phone_number: '555-1234',
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
    }

    protected function loginAsAdmin(): void
    {
        $this->withSession(['person_id' => 1, 'menu_group' => 'office']);
    }

    protected function loginAsNonAdmin(int $personId): void
    {
        $this->withSession(['person_id' => $personId, 'menu_group' => 'home']);
    }

    public function testNonAdminCannotViewAdminAccount(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAsNonAdmin($nonAdminId);
        
        $response = $this->get('/employees/view/1');
        
        $response->assertRedirect();
        $this->assertStringContainsString('no_access', (string) $response->getRedirectUrl());
    }

    public function testNonAdminCannotModifyAdminAccount(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAsNonAdmin($nonAdminId);
        
        $response = $this->post('/employees/save/1', [
            'first_name' => 'Hacked',
            'last_name' => 'Admin',
            'email' => 'hacked@evil.com',
            'username' => 'admin',
        ]);
        
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('admin', strtolower($result['message']));
    }

    public function testNonAdminCannotDeleteAdminAccount(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAsNonAdmin($nonAdminId);
        
        $response = $this->post('/employees/delete', [
            'ids' => ['1'],
        ]);
        
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('admin', strtolower($result['message']));
    }

    public function testNonAdminCannotGrantPermissionsTheyDontHave(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAsNonAdmin($nonAdminId);

        $targetEmployeeId = $this->createEmployee(email: 'test@test.com', username: 'testuser');

        $this->post('/employees/save/' . $targetEmployeeId, [
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'email' => 'test@test.com',
            'username' => 'testuser',
            'language' => 'en:english',
            'grant_config' => 'config',
            'grant_giftcards' => 'giftcards',
        ]);

        $employeeModel = model(Employee::class);
        $hasConfigGrant = $employeeModel->has_grant('config', $targetEmployeeId);
        $hasGiftcardsGrant = $employeeModel->has_grant('giftcards', $targetEmployeeId);

        $this->assertFalse($hasConfigGrant);
        $this->assertFalse($hasGiftcardsGrant);
    }

    public function testAdminCanModifyAnyAccount(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAsAdmin();
        
        $response = $this->post('/employees/save/' . $nonAdminId, [
            'first_name' => 'Modified',
            'last_name' => 'User',
            'email' => 'modified@test.com',
            'username' => 'modified',
            'language' => 'en:english',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testAdminCanDeleteAnyAccount(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAsAdmin();
        
        $response = $this->post('/employees/delete', [
            'ids' => [(string)$nonAdminId],
        ]);
        
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testUserCanModifyOwnAccount(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAsNonAdmin($nonAdminId);
        
        $response = $this->post('/employees/save/' . $nonAdminId, [
            'first_name' => 'Modified',
            'last_name' => 'OwnAccount',
            'email' => 'own@test.com',
            'username' => 'owned',
            'language' => 'en:english',
        ]);
        
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testModify_RejectsNonAdminModifyingMorePrivilegedAccount(): void
    {
        $currentPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $targetPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($currentPersonId);

        $response = $this->post('/employees/save/' . $targetPersonId, [
            'first_name' => 'Taken',
            'last_name'  => 'Over',
            'email'      => 'takeover@test.com',
            'username'   => 'takeover_' . uniqid(),
            'language'   => 'en:english',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testDelete_RejectsNonAdminDeletingMorePrivilegedAccount(): void
    {
        $currentPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $targetPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($currentPersonId);

        $response = $this->post('/employees/delete', [
            'ids' => [(string) $targetPersonId]
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $employeeRow = $this->db->table('employees')
            ->where('person_id', $targetPersonId)
            ->get()
            ->getRow();
        $this->assertInstanceOf(stdClass::class, $employeeRow, 'More-privileged employee must not be deleted');
        $this->assertSame(0, (int) $employeeRow->deleted, 'More-privileged employee must not be soft-deleted');

        $grantRows = $this->db->table('grants')
            ->where('person_id', $targetPersonId)
            ->get()
            ->getResult();
        $this->assertNotEmpty($grantRows, 'More-privileged employee must retain their grants');
    }

    public function testView_RejectsNonAdminViewingMorePrivilegedAccount(): void
    {
        $currentPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $targetPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($currentPersonId);

        $response = $this->get('/employees/view/' . $targetPersonId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', (string) $response->getRedirectUrl());
    }

    public function testModify_AcceptsNonAdminModifyingLessPrivilegedAccount(): void
    {
        $currentPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $targetPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($currentPersonId);

        $response = $this->post('/employees/save/' . $targetPersonId, [
            'first_name' => 'Managed',
            'last_name'  => 'Employee',
            'email'      => 'managed' . uniqid() . '@test.com',
            'username'   => 'managed_' . uniqid(),
            'language'   => 'en:english',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testDelete_AcceptsNonAdminDeletingLessPrivilegedAccount(): void
    {
        $currentPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $targetPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($currentPersonId);

        $response = $this->post('/employees/delete', [
            'ids' => [(string) $targetPersonId]
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testPermissionDelegationRule(): void
    {
        $permissionsRequested = ['customers', 'employees', 'sales', 'config'];
        $userPermissions = ['customers', 'sales'];
        
        $granted = [];
        foreach ($permissionsRequested as $perm) {
            if (in_array($perm, $userPermissions)) {
                $granted[] = $perm;
            }
        }
        
        $this->assertEquals(['customers', 'sales'], $granted);
    }

    public function testAdminCanGrantAnyPermission(): void
    {
        $employeeId = $this->createNonAdminEmployee();
        $this->loginAsAdmin();

        putenv('DISALLOW_GRANT_CHANGE=false');

        $permissionsRequested = ['customers', 'employees', 'sales', 'config'];

        $postData = [
            'first_name' => 'NonAdmin',
            'last_name'  => 'User',
            'email'      => 'nonadmin@test.com',
            'username'   => 'grantany' . uniqid(),
            'language'   => 'en:english',
        ];
        foreach ($permissionsRequested as $perm) {
            $postData['grant_' . $perm] = $perm;
        }

        $response = $this->post('/employees/save/' . $employeeId, $postData);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $employeeModel = model(Employee::class);
        foreach ($permissionsRequested as $perm) {
            $this->assertTrue($employeeModel->has_grant($perm, $employeeId));
        }
    }

    public function testGrantChangeRequestFailsWhenGrantChangeDisallowed(): void
    {
        // Target holds customers+sales but NOT employees, so requesting the
        // employees grant is a genuine change that DISALLOW_GRANT_CHANGE=true
        // must reject (leaving the grant set untouched).
        $unique = uniqid();
        $employeeId = $this->createEmployee(
            email:    "disallow{$unique}@test.com",
            username: "disallow{$unique}",
            grants: [
                ['permission_id' => 'customers', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsAdmin();

        putenv('DISALLOW_GRANT_CHANGE=true');

        $response = $this->post('/employees/save/' . $employeeId, [
            'first_name'      => 'NonAdmin',
            'last_name'       => 'User',
            'email'           => "disallow{$unique}@test.com",
            'username'        => "disallow{$unique}",
            'language'        => 'en:english',
            'grant_employees' => 'employees',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $employeeModel = model(Employee::class);
        $this->assertTrue($employeeModel->has_grant('customers', $employeeId));
        $this->assertTrue($employeeModel->has_grant('sales', $employeeId));
        $this->assertFalse($employeeModel->has_grant('employees', $employeeId));
    }

    public function testNewEmployeeCreationWithGrantsFailsWhenGrantChangeDisallowed(): void
    {
        $this->loginAsAdmin();

        putenv('DISALLOW_GRANT_CHANGE=true');

        $response = $this->post('/employees/save', [
            'first_name'      => 'Brand',
            'last_name'       => 'New',
            'email'           => 'brandnew@test.com',
            'username'        => 'brandnew',
            'password'        => 'password123',
            'grant_customers' => 'customers',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $createdEmployee = $this->db->table('employees')->where('username', 'brandnew')->get()->getRow();
        $this->assertNull($createdEmployee);
    }

    public function testGrantChangeRequestSucceedsWhenGrantChangeAllowed(): void
    {
        $employeeId = $this->createNonAdminEmployee();
        $this->loginAsAdmin();

        putenv('DISALLOW_GRANT_CHANGE=false');

        $response = $this->post('/employees/save/' . $employeeId, [
            'first_name'      => 'NonAdmin',
            'last_name'       => 'User',
            'email'           => 'nonadmin@test.com',
            'username'        => 'grantsucc',
            'language'        => 'en:english',
            'grant_employees' => 'employees',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $employeeModel = model(Employee::class);
        $this->assertTrue($employeeModel->has_grant('employees', $employeeId));
        $this->assertFalse($employeeModel->has_grant('customers', $employeeId));
        $this->assertFalse($employeeModel->has_grant('sales', $employeeId));
    }

    public function testNewEmployeeCreationWithGrantsSucceedsWhenGrantChangeAllowed(): void
    {
        $this->loginAsAdmin();

        putenv('DISALLOW_GRANT_CHANGE=false');

        $response = $this->post('/employees/save', [
            'first_name'      => 'Brand',
            'last_name'       => 'New2',
            'email'           => 'brandnew2@test.com',
            'phone_number'    => '555-1234',
            'address_1'       => '',
            'address_2'       => '',
            'city'            => '',
            'state'           => '',
            'zip'             => '',
            'country'         => '',
            'comments'        => '',
            'username'        => 'brandnew2',
            'password'        => 'password123',
            'language'        => 'en:english',
            'grant_customers' => 'customers',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $createdEmployee = $this->db->table('employees')->where('username', 'brandnew2')->get()->getRow();
        $this->assertInstanceOf(\stdClass::class, $createdEmployee);

        $employeeModel = model(Employee::class);
        $this->assertTrue($employeeModel->has_grant('customers', (int) $createdEmployee->person_id));
    }

    public function testNonAdminCannotResetPasswordOfMorePrivilegedEmployee(): void
    {
        $callerId = $this->createEmployee(
            email: 'caller5c7f@test.com',
            username: 'caller5c7f_' . uniqid(),
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ],
        );
        $targetId = $this->createEmployee(
            email: 'target5c7f@test.com',
            username: 'target5c7f_' . uniqid(),
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($callerId);

        $response = $this->post('/employees/save/' . $targetId, [
            'first_name' => 'Target',
            'last_name'  => 'User',
            'email'      => 'target5c7f@test.com',
            'username'   => 'target5c7f',
            'password'   => 'PwnedByCaller123!',
            'language'   => 'en:english',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('admin', strtolower($result['message']));
    }

    public function testNonAdminCannotDeleteMorePrivilegedEmployee(): void
    {
        $callerId = $this->createEmployee(
            email: 'caller5c7fdel@test.com',
            username: 'caller5c7fdel_' . uniqid(),
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ],
        );
        $targetId = $this->createEmployee(
            email: 'target5c7fdel@test.com',
            username: 'target5c7fdel_' . uniqid(),
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($callerId);

        $response = $this->post('/employees/delete', ['ids' => [(string)$targetId]]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testNonAdminSubsetsCanStillManage(): void
    {
        $callerId = $this->createEmployee(
            email: 'callersubset@test.com',
            username: 'callersubset_' . uniqid(),
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
                ['permission_id' => 'office', 'menu_group' => 'home'],
            ],
        );
        $targetId = $this->createEmployee(
            email: 'targetsubset@test.com',
            username: 'targetsubset_' . uniqid(),
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'home'],
                ['permission_id' => 'office', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($callerId);

        $response = $this->post('/employees/save/' . $targetId, [
            'first_name' => 'Target',
            'last_name'  => 'User',
            'email'      => 'targetsubset@test.com',
            'username'   => 'targetsubset',
            'language'   => 'en:english',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testNonAdminDeleteRejectsMixedSelectionWithDeniedTarget(): void
    {
        $callerId = $this->createEmployee(
            email: 'mixeddel@test.com',
            username: 'mixeddel_' . uniqid(),
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ],
        );

        $allowedId = $this->createEmployee(
            email: 'allowedmixed@test.com',
            username: 'allowedmixed_' . uniqid(),
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ],
        );

        $deniedId = $this->createEmployee(
            email: 'deniedmixed@test.com',
            username: 'deniedmixed_' . uniqid(),
            grants: [
                ['permission_id' => 'config', 'menu_group' => 'home'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ],
        );

        $this->loginAsNonAdmin($callerId);

        $response = $this->post('/employees/delete', ['ids' => [(string)$allowedId, (string)$deniedId]]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        // Verify both employees still exist with their original grants
        $db = \Config\Database::connect();
        $allowedAfter = $db->table('employees')->where('person_id', $allowedId)->get()->getRowArray();
        $deniedAfter = $db->table('employees')->where('person_id', $deniedId)->get()->getRowArray();
        $this->assertNotNull($allowedAfter, 'Allowed employee should not be deleted');
        $this->assertNotNull($deniedAfter, 'Denied employee should not be deleted');
        $this->assertSame(0, (int) $allowedAfter['deleted'], 'Allowed employee must not be soft-deleted');
        $this->assertSame(0, (int) $deniedAfter['deleted'], 'Denied employee must not be soft-deleted');
    }

    public function testNonAdminSubsetDeleteSucceedsForSubsetGrants(): void
    {
        $callerId = $this->createEmployee(
            email: 'subsetdel@test.com',
            username: 'subsetdel_' . uniqid(),
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'home', 'menu_group' => 'home'],
                ['permission_id' => 'office', 'menu_group' => 'home'],
            ],
        );

        $targetId = $this->createEmployee(
            email: 'targetsubsetdel@test.com',
            username: 'targetsubsetdel',
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'home'],
                ['permission_id' => 'office', 'menu_group' => 'home'],
            ],
        );

        $this->loginAsNonAdmin($callerId);

        $response = $this->post('/employees/delete', ['ids' => [(string)$targetId]]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        // Verify the target was soft-deleted
        $db = \Config\Database::connect();
        $deleted = $db->table('employees')->where('person_id', $targetId)->get()->getRowArray();
        $this->assertNotNull($deleted, 'Target should still exist in DB');
        $this->assertArrayHasKey('deleted', $deleted, 'Existing keys are: ' . implode(', ', array_keys($deleted)));
        $this->assertSame('1', $deleted['deleted'], 'Target should be soft-deleted');
    }

    public function testGetView_RejectsNonAdminViewingMorePrivilegedAccount(): void
    {
        $callerId = $this->createEmployee(
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $targetId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($callerId);

        $response = $this->get('/employees/view/' . $targetId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', (string) $response->getRedirectUrl());
    }

    public function testPostDelete_RejectsMorePrivilegedAccountAndRetainsItsGrants(): void
    {
        $callerId = $this->createEmployee(
            grants: [
                ['permission_id' => 'employees', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $targetId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $this->loginAsNonAdmin($callerId);

        $grantsBefore = $this->fetchGrantSet($targetId);

        $response = $this->post('/employees/delete', ['ids' => [(string) $targetId]]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $employeeRow = $this->db->table('employees')->where('person_id', $targetId)->get()->getRow();
        $this->assertInstanceOf(\stdClass::class, $employeeRow, 'More-privileged employee must not be deleted');
        $this->assertSame(0, (int) $employeeRow->deleted, 'More-privileged employee must not be soft-deleted');

        $this->assertNotEmpty($grantsBefore, 'Fixture target must have grants before the request');
        $this->assertSame($grantsBefore, $this->fetchGrantSet($targetId), 'More-privileged employee must retain exactly their original grants');
    }

    /**
     * @return list<string> sorted "permission_id|menu_group" entries for the employee
     */
    private function fetchGrantSet(int $personId): array
    {
        $rows = $this->db->table('grants')
            ->select('permission_id, menu_group')
            ->where('person_id', $personId)
            ->get()
            ->getResultArray();

        $set = array_map(
            static fn(array $row): string => $row['permission_id'] . '|' . $row['menu_group'],
            $rows
        );
        sort($set);

        return $set;
    }
}
