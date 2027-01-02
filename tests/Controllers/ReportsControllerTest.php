<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Models\Employee;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;

/**
 * Regression tests for the reports permission bypass
 *
 * Reports::__construct() previously derived the report method name from
 * $request->getUri()->getSegment(2), which CodeIgniter decodes once, while
 * the router decodes the same path a second time before dispatch. Encoding
 * the report name's underscore as %255F meant the constructor saw no
 * underscore, skipped the has_grant() check entirely, and the router still
 * dispatched to the real (double-decoded) method — letting any authenticated
 * employee read reports they had no grant for.
 */
final class ReportsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    /**
     * Set up test environment
     */
    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        config(OSPOS::class)->update_settings();
    }

    /**
     * Create a non-admin employee for testing
     * @param array<string, mixed> $overrides
     */
    protected function createNonAdminEmployee(array $overrides = []): int
    {
        $uniqueSuffix = uniqid();

        $personData = [
            'first_name'   => $overrides['first_name'] ?? 'NonAdmin',
            'last_name'    => $overrides['last_name'] ?? 'User',
            'email'        => $overrides['email'] ?? "nonadmin{$uniqueSuffix}@test.com",
            'phone_number' => $overrides['phone_number'] ?? '555-1234',
        ];

        $employeeData = [
            'username'      => $overrides['username'] ?? "nonadmin{$uniqueSuffix}",
            'password'      => password_hash($overrides['password'] ?? 'password123', PASSWORD_DEFAULT),
            'hash_version'  => 2,
            'language_code' => 'en',
            'language'      => 'english',
        ];

        $grantsData = $overrides['grants'] ?? [
            ['permission_id' => 'customers', 'menu_group' => 'home'],
            ['permission_id' => 'sales', 'menu_group' => 'home'],
        ];

        $employeeModel = model(Employee::class);
        $saved = $employeeModel->save_employee($personData, $employeeData, $grantsData, NEW_ENTRY);

        $this->assertTrue($saved, 'Failed to save non-admin employee fixture.');
        $this->assertArrayHasKey('person_id', $personData, 'Saved employee fixture missing person_id.');

        return (int) $personData['person_id'];
    }

    /**
     * Log in as the given employee
     */
    protected function loginAs(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    /**
     * A non-admin employee with no reports_customers grant must be denied
     * access to the summary_customers report.
     */
    public function testNonAdminWithoutReportGrantIsDeniedSummaryCustomers(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'username' => 'summarycustomersdenied',
            'email'    => 'summarycustomersdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($nonAdminId);

        $response = $this->get('/reports/summary_customers');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports_customers', (string) $response->getRedirectUrl());
    }

    /**
     * Regression test for the double-URL-encoding bypass itself: replacing
     * the underscore with %255F must not change the outcome versus the
     * plain request in testNonAdminWithoutReportGrantIsDeniedSummaryCustomers().
     */
    public function testDoubleEncodedUnderscoreCannotBypassSummaryCustomersGrantCheck(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'username' => 'summarybypassdenied',
            'email'    => 'summarybypassdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($nonAdminId);

        $response = $this->get('/reports/summary%255Fcustomers');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports', (string) $response->getRedirectUrl());
    }

    /**
     * Same bypass attempt against a different report prefix, to confirm the
     * fix isn't narrowly specific to the summary_ prefix's regex path.
     */
    public function testDoubleEncodedUnderscoreCannotBypassDetailedSalesGrantCheck(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'username' => 'detailedbypassdenied',
            'email'    => 'detailedbypassdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($nonAdminId);

        $response = $this->get('/reports/detailed%255Fsales');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports', (string) $response->getRedirectUrl());
    }

    /**
     * An employee with the reports_customers grant must be able to access
     * the summary_customers report.
     */
    public function testEmployeeWithReportGrantCanAccessSummaryCustomers(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'reportviewer',
            'email'    => 'reportviewer@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/summary_customers');

        $response->assertStatus(200);
    }

    /**
     * An employee with the base reports grant plus a submodule grant must be
     * able to access the base /reports listing route (no submodule id derivable).
     */
    public function testEmployeeWithReportsGrantCanAccessBaseReportsIndex(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'reportsindexviewer',
            'email'    => 'reportsindexviewer@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports');

        $response->assertStatus(200);
    }

    /**
     * Seed a customer whose company_name holds an attacker-controlled XSS payload.
     * company_name is stored raw on save (not nameize()'d), mirroring what an
     * attacker with customer-management permission can persist.
     */
    protected function createCustomerWithCompanyName(string $companyName): int
    {
        $db = Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Mallory',
            'last_name'    => 'Attacker',
            'phone_number' => '555-0100',
            'email'        => 'mallory-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'        => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('customers')->insert([
            'person_id'    => $personId,
            'employee_id'  => 1,
            'company_name' => $companyName,
            'points'       => 0,
        ]);

        return $personId;
    }

    /**
     * The detailed sales row refresh endpoint must require reports_sales.
     */
    public function testGetGet_detailed_sales_row_RequiresReportsSalesGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'salesrowdenied',
            'email'    => 'salesrowdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/get_detailed_sales_row/1');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports_sales', (string) $response->getRedirectUrl());
    }

    /**
     * The detailed receivings row refresh endpoint must require reports_receivings.
     */
    public function testGetGet_detailed_receivings_row_RequiresReportsReceivingsGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'receivingsrowdenied',
            'email'    => 'receivingsrowdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/get_detailed_receivings_row/1');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports_receivings', (string) $response->getRedirectUrl());
    }

    /**
     * The detailed item sales input form must require reports_sales.
     */
    public function testDateInputItemSales_RequiresReportsSalesGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'itemsalesinputdenied',
            'email'    => 'itemsalesinputdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/detailed_item_sales');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports_sales', (string) $response->getRedirectUrl());
    }

    /**
     * The detailed item sales input form must accept the reports_sales grant.
     */
    public function testDateInputItemSales_AcceptsReportsSalesGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'itemsalesinputallowed',
            'email'    => 'itemsalesinputallowed@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/detailed_item_sales');

        $response->assertStatus(200);
    }

    /**
     * A customer's company_name may hold an attacker-controlled XSS payload.
     * The Specific Customer report input page must render it as escaped text in
     * the dropdown label, never as live HTML (form_dropdown() does not escape).
     */
    public function testSpecificCustomerReportEscapesCustomerCompanyName(): void
    {
        $payload = '<img src=x onerror=alert(1)>';
        $this->createCustomerWithCompanyName($payload);

        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificreportviewer',
            'email'    => 'specificreportviewer@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_customers');

        $response->assertStatus(200);
        $body = (string) $response->getBody();

        $this->assertStringContainsString('Mallory', $body, 'Seeded customer missing from the Specific Customer report dropdown.');
        $this->assertStringNotContainsString($payload, $body, 'Raw XSS payload leaked into the Specific Customer report dropdown.');
    }

    /**
     * The specific customer report title must include the customer's company name.
     */
    public function testSpecificCustomerReportTitleIncludesCompanyName(): void
    {
        $customerId = $this->createCustomerWithCompanyName('Acme');

        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificreporttitle',
            'email'    => 'specificreporttitle@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get("/reports/specific_customers/2000-01-01/2099-12-31/{$customerId}/complete/all");

        $response->assertStatus(200);
        $this->assertStringContainsString('Mallory Attacker [ Acme ] ' . lang('Reports.report'), (string) $response->getBody());
    }

    /**
     * The specific customer input helper (explicit route /specific_customers) lists all customers and
     * must require the reports_customers grant, not just the parent reports grant.
     */
    public function testSpecificCustomersInput_RequiresReportsCustomersGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificcustinputdenied',
            'email'    => 'specificcustinputdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_customers');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports_customers', (string) $response->getRedirectUrl());
    }

    /**
     * An employee with the reports_customers grant must be able to access
     * the specific customer input helper.
     */
    public function testSpecificCustomersInput_AcceptsReportsCustomersGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificcustinputallowed',
            'email'    => 'specificcustinputallowed@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_customers');

        $response->assertStatus(200);
    }

    /**
     * The specific employee input helper (explicit route /specific_employees) lists all employees and
     * must require the reports_employees grant.
     */
    public function testSpecificEmployeesInput_RequiresReportsEmployeesGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificempinputdenied',
            'email'    => 'specificempinputdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_employees');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports_employees', (string) $response->getRedirectUrl());
    }

    /**
     * An employee with the reports_employees grant must be able to access
     * the specific employee input helper.
     */
    public function testSpecificEmployeesInput_AcceptsReportsEmployeesGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificempinputallowed',
            'email'    => 'specificempinputallowed@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_employees', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_employees');

        $response->assertStatus(200);
    }

    /**
     * The specific supplier input helper (explicit route /specific_suppliers) lists all suppliers and
     * must require the reports_suppliers grant.
     */
    public function testSpecificSuppliersInput_RequiresReportsSuppliersGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificsupinputdenied',
            'email'    => 'specificsupinputdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_suppliers');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/index/reports/reports_suppliers', (string) $response->getRedirectUrl());
    }

    /**
     * An employee with the reports_suppliers grant must be able to access
     * the specific supplier input helper.
     */
    public function testSpecificSuppliersInput_AcceptsReportsSuppliersGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificsupinputallowed',
            'email'    => 'specificsupinputallowed@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_suppliers', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_suppliers');

        $response->assertStatus(200);
    }

    // ---- Report sub-permission bypass by case variation ----

    public function testSummarySalesRejectsUpperCaseMethodBypass(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'capsbypassdenied',
            'email'    => 'capsbypassdenied@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_inventory', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/summary_SALES/2000-01-01/2099-12-31/all/all');

        $response->assertRedirect();
    }

    public function testSummarySalesAcceptsLowerCaseMethod(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'capsbypassallowed',
            'email'    => 'capsbypassallowed@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/summary_sales/2000-01-01/2099-12-31/all/all');

        $response->assertStatus(200);
    }
}
