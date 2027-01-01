<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Sale;
use CodeIgniter\BaseModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use ReflectionProperty;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\FailedQueryConnectionTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\SaleFixtureTrait;

/**
 * Regression tests: Sale::save_value() must reject
 * (and roll back) a payment that would overdraw a gift card or a customer's
 * reward points, instead of silently applying a stale/negative balance.
 */
final class SaleTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;
    use FailedQueryConnectionTrait;
    use ItemFixtureTrait;
    use SaleFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private const LOCATION_ID = 1;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        config(OSPOS::class)->update_settings();
        $this->dropSaleTempTables();
    }

    protected function tearDown(): void
    {
        $this->deleteSalesWithLines();
        $this->dropSaleTempTables();

        parent::tearDown();
    }

    protected function createGiftcard(float $value): int
    {
        $giftcardNumber = random_int(1000000, 9999999);

        \Config\Database::connect()->table('giftcards')->insert([
            'giftcard_number' => $giftcardNumber,
            'value'           => $value,
            'deleted'         => 0,
            'person_id'       => null,
        ]);

        return $giftcardNumber;
    }

    protected function createCustomerWithPoints(int $points): int
    {
        $db = \Config\Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Reward',
            'last_name'    => 'Customer',
            'phone_number' => '555-0300',
            'email'        => 'customer-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('customers')->insert([
            'person_id'   => $personId,
            'employee_id' => 1,
            'points'      => $points,
        ]);

        return $personId;
    }

    /**
     * @return array<int, array<string, float|int|string>>
     */
    protected function buildCartLine(int $itemId, float $quantity, float $price): array
    {
        return [
            0 => [
                'item_id'       => $itemId,
                'line'          => 0,
                'description'   => 'Test Item',
                'serialnumber'  => '',
                'quantity'      => $quantity,
                'discount'      => 0,
                'discount_type' => 0,
                'cost_price'    => 1.00,
                'price'         => $price,
                'item_location' => self::LOCATION_ID,
                'print_option'  => 0,
            ],
        ];
    }

    protected function countSalesRows(): int
    {
        return \Config\Database::connect()->table('sales')->countAllResults();
    }

    protected function getGiftcardValue(int $giftcardNumber): float
    {
        $row = \Config\Database::connect()->table('giftcards')
            ->where('giftcard_number', $giftcardNumber)
            ->get()
            ->getRow();

        return (float) $row->value;
    }

    protected function getCustomerPoints(int $personId): int
    {
        $row = \Config\Database::connect()->table('customers')
            ->where('person_id', $personId)
            ->get()
            ->getRow();

        return (int) $row->points;
    }

    public function testSaveValue_RejectsCompletingSaleThatIsNoLongerSuspended(): void
    {
        $employeeId = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(100.00);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) SUSPENDED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            [],
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);

        $saleStatus = (string) COMPLETED;
        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test completed sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame($saleId, $result);
        $balanceAfterCompletion = $this->getGiftcardValue($giftcardNumber);
        $this->assertEqualsWithDelta(70.00, $balanceAfterCompletion, 0.001);

        $db = Database::connect();
        $paymentColumns = 'sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, employee_id, reference_code';
        $paymentsAfterCompletion = $db->table('sales_payments')->select($paymentColumns)->where('sale_id', $saleId)->orderBy('payment_id', 'ASC')->get()->getResultArray();
        $itemsAfterCompletion = $db->table('sales_items')->where('sale_id', $saleId)->orderBy('line', 'ASC')->get()->getResultArray();
        $statusAfterCompletion = (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status;
        $this->assertCount(1, $paymentsAfterCompletion);
        $this->assertCount(1, $itemsAfterCompletion);
        $this->assertSame(COMPLETED, $statusAfterCompletion);

        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test completed sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(-1, $result);
        $this->assertEqualsWithDelta($balanceAfterCompletion, $this->getGiftcardValue($giftcardNumber), 0.001);
        $this->assertSame($paymentsAfterCompletion, $db->table('sales_payments')->select($paymentColumns)->where('sale_id', $saleId)->orderBy('payment_id', 'ASC')->get()->getResultArray());
        $this->assertSame($itemsAfterCompletion, $db->table('sales_items')->where('sale_id', $saleId)->orderBy('line', 'ASC')->get()->getResultArray());
        $this->assertSame($statusAfterCompletion, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
    }

    public function testSaveValue_AcceptsResuspendingSuspendedSale(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) SUSPENDED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            [],
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);

        $items = $this->buildCartLine($itemId, 2.5, 12.00);
        $payments = [
            [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame($saleId, $result);

        $db = Database::connect($this->DBGroup);
        $this->assertSame(SUSPENDED, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
        $savedItems = $db->table('sales_items')->where('sale_id', $saleId)->get()->getResultArray();
        $savedPayments = $db->table('sales_payments')->where('sale_id', $saleId)->get()->getResultArray();
        $this->assertCount(1, $savedItems);
        $this->assertCount(1, $savedPayments);
        $this->assertSame($items[0]['item_id'], (int) $savedItems[0]['item_id']);
        $this->assertSame($items[0]['quantity'], (float) $savedItems[0]['quantity_purchased']);
        $this->assertSame($items[0]['price'], (float) $savedItems[0]['item_unit_price']);
        $this->assertSame($payments[0]['payment_type'], $savedPayments[0]['payment_type']);
        $this->assertSame($payments[0]['payment_amount'], (float) $savedPayments[0]['payment_amount']);
    }

    public function testSaveValue_ReturnsFailureWhenSuspendedSaleLockQueryFails(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) SUSPENDED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);

        $db = Database::connect($this->DBGroup);
        $itemsBeforeFailure = $db->table('sales_items')->where('sale_id', $saleId)->countAllResults();
        $paymentsBeforeFailure = $db->table('sales_payments')->where('sale_id', $saleId)->countAllResults();
        $this->assertSame(1, $itemsBeforeFailure);
        $this->assertSame(1, $paymentsBeforeFailure);

        $connection = $this->getMockBuilder($db::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['query'])
            ->getMock();
        $connection->connID = $db->connID;
        $connection->setPrefix($db->getPrefix());
        $connection->method('query')->willReturnCallback(
            static function (string $sql, mixed $binds = null, bool $setEscapeFlags = true, string $queryClass = '') use ($db, $connection): mixed {
                if (str_contains($sql, 'FOR UPDATE')) {
                    self::assertSame(1, $connection->transDepth);
                    (new ReflectionProperty(BaseConnection::class, 'transStatus'))->setValue($connection, false);

                    return false;
                }

                return $db->query($sql, $binds, $setEscapeFlags, $queryClass);
            }
        );

        $saleModel = new Sale();
        (new ReflectionProperty(BaseModel::class, 'db'))->setValue($saleModel, $connection);
        $saleStatus = (string) COMPLETED;

        try {
            $result = $saleModel->save_value(
                $saleId,
                $saleStatus,
                $items,
                NEW_ENTRY,
                $employeeId,
                'test completed sale',
                null,
                null,
                null,
                SALE_TYPE_POS,
                $payments,
                null,
                $salesTaxes
            );

            $this->assertSame(-1, $result);
            $this->assertSame(0, $connection->transDepth);
            $this->assertSame(SUSPENDED, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
            $this->assertSame($itemsBeforeFailure, $db->table('sales_items')->where('sale_id', $saleId)->countAllResults());
            $this->assertSame($paymentsBeforeFailure, $db->table('sales_payments')->where('sale_id', $saleId)->countAllResults());
        } finally {
            $connection->transRollback();
        }
    }

    public function testSaveValue_RejectsUnknownSaleId(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];
        $db = Database::connect($this->DBGroup);
        $unknownSaleId = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id + 1;
        $salesBefore = $this->countSalesRows();
        $itemsBefore = $db->table('sales_items')->countAllResults();
        $paymentsBefore = $db->table('sales_payments')->countAllResults();

        $result = $saleModel->save_value(
            $unknownSaleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test unknown sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(-1, $result);
        $this->assertSame($salesBefore, $this->countSalesRows());
        $this->assertSame($itemsBefore, $db->table('sales_items')->countAllResults());
        $this->assertSame($paymentsBefore, $db->table('sales_payments')->countAllResults());
        $this->assertSame(0, $db->transDepth);
    }

    public function testSaveValue_CreditsGiftcardOnceWhenSuspendedReturnIsCompletedFromTwoConnections(): void
    {
        $employeeId = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(50.00);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) SUSPENDED;
        $items = $this->buildCartLine($itemId, -1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount' => -30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);

        $db = Database::connect($this->DBGroup);
        $otherConnection = Database::connect($this->DBGroup, false);

        try {
            $otherSaleModel = new Sale();
            (new ReflectionProperty(BaseModel::class, 'db'))->setValue($otherSaleModel, $otherConnection);
            $saleStatus = (string) COMPLETED;

            $result = $otherSaleModel->save_value(
                $saleId,
                $saleStatus,
                $items,
                NEW_ENTRY,
                $employeeId,
                'test completed return',
                null,
                null,
                null,
                SALE_TYPE_RETURN,
                $payments,
                null,
                $salesTaxes
            );

            $this->assertSame($saleId, $result);
            $this->assertSame(0, $otherConnection->transDepth);

            $result = $saleModel->save_value(
                $saleId,
                $saleStatus,
                $items,
                NEW_ENTRY,
                $employeeId,
                'test duplicate completed return',
                null,
                null,
                null,
                SALE_TYPE_RETURN,
                $payments,
                null,
                $salesTaxes
            );

            $this->assertSame(-1, $result);
            $this->assertSame(0, $db->transDepth);
            $this->assertEqualsWithDelta(80.00, $this->getGiftcardValue($giftcardNumber), 0.001);
            $this->assertSame(COMPLETED, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
            $this->assertSame(1, $db->table('sales_payments')->where('sale_id', $saleId)->countAllResults());
        } finally {
            $otherConnection->transRollback();
            $otherConnection->close();
        }
    }

    public function testSaveValue_RejectsCompletionWhileAnotherConnectionHoldsSaleLock(): void
    {
        $employeeId = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(50.00);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) SUSPENDED;
        $items = $this->buildCartLine($itemId, -1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount' => -30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);

        $db = Database::connect($this->DBGroup);
        $lockWaitTimeout = (int) $db->query('SELECT @@SESSION.innodb_lock_wait_timeout AS lock_wait_timeout')->getRow()->lock_wait_timeout;
        $otherConnection = Database::connect($this->DBGroup, false);

        try {
            $this->assertTrue($otherConnection->transBegin());
            $lockedSale = $otherConnection->query(
                'SELECT sale_status FROM ' . $otherConnection->prefixTable('sales') . ' WHERE sale_id = ? FOR UPDATE',
                [$saleId]
            )->getRow();
            $this->assertSame(SUSPENDED, (int) $lockedSale->sale_status);
            $db->query('SET SESSION innodb_lock_wait_timeout = 1');
            $saleStatus = (string) COMPLETED;

            $result = $saleModel->save_value(
                $saleId,
                $saleStatus,
                $items,
                NEW_ENTRY,
                $employeeId,
                'test locked return',
                null,
                null,
                null,
                SALE_TYPE_RETURN,
                $payments,
                null,
                $salesTaxes
            );

            $this->assertSame(-1, $result);
            $this->assertStringContainsString('FOR UPDATE', (string) $db->getLastQuery());
            $this->assertSame(0, $db->transDepth);
            $this->assertTrue($otherConnection->transRollback());
            $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);
            $this->assertSame(SUSPENDED, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
        } finally {
            $otherConnection->transRollback();
            $otherConnection->close();
            $db->transRollback();
            $db->resetTransStatus();
            $db->query('SET SESSION innodb_lock_wait_timeout = ?', [$lockWaitTimeout]);
        }
    }

    public function testSaveValue_CreditsGiftcardOnceWhenCompletionWaitsOnLockedSuspendedReturn(): void
    {
        $employeeId = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(50.00);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) SUSPENDED;
        $items = $this->buildCartLine($itemId, -1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount' => -30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);

        $completionArgs = [
            $saleId, (string) COMPLETED, $items, NEW_ENTRY, $employeeId, 'test completed return',
            null, null, null, SALE_TYPE_RETURN, $payments, null, $salesTaxes,
        ];
        $db = Database::connect($this->DBGroup);
        $otherConnection = Database::connect($this->DBGroup, false);
        $argsFile = tempnam(sys_get_temp_dir(), 'race_sale_');
        $readyFile = tempnam(sys_get_temp_dir(), 'race_ready_');
        $goFile = tempnam(sys_get_temp_dir(), 'race_go_');
        $process = null;
        $pipes = [];

        try {
            unlink($readyFile);
            file_put_contents($argsFile, json_encode($completionArgs, JSON_THROW_ON_ERROR));
            $otherSaleModel = new Sale();
            (new ReflectionProperty(BaseModel::class, 'db'))->setValue($otherSaleModel, $otherConnection);
            $this->assertTrue($otherConnection->transBegin());
            $lockedSale = $otherConnection->query(
                'SELECT sale_status FROM ' . $otherConnection->prefixTable('sales') . ' WHERE sale_id = ? FOR UPDATE',
                [$saleId]
            )->getRow();
            $this->assertSame(SUSPENDED, (int) $lockedSale->sale_status);

            $baseEnv = array_filter($_SERVER, is_scalar(...));
            $env = array_merge($baseEnv, ['RACE_READY_FILE' => $readyFile, 'RACE_GO_FILE' => $goFile]);
            $process = proc_open(
                [PHP_BINARY, ROOTPATH . 'tests/Support/RaceWorker.php', 'completeSale', $argsFile],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                ROOTPATH,
                $env
            );
            $this->assertIsResource($process);
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $output = '';
            $error = '';
            $deadline = microtime(true) + 5.0;

            while (true) {
                $output .= stream_get_contents($pipes[1]);
                $error .= stream_get_contents($pipes[2]);
                $status = proc_get_status($process);
                $this->assertTrue($status['running'], 'Sale worker exited before waiting on the lock: ' . $error);
                $waiting = $db->query(
                    "SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE '%FOR UPDATE%'"
                )->getRow();

                if ($waiting !== null) {
                    break;
                }

                if (microtime(true) >= $deadline) {
                    $this->fail('Sale worker did not enter LOCK WAIT within 5 seconds: ' . $error);
                }

                usleep(1000);
            }

            $this->assertSame($saleId, $otherSaleModel->save_value(...$completionArgs));
            $this->assertSame(1, $otherConnection->transDepth);
            $this->assertTrue($otherConnection->transCommit());
            $deadline = microtime(true) + 15.0;

            while (true) {
                $output .= stream_get_contents($pipes[1]);
                $error .= stream_get_contents($pipes[2]);
                $status = proc_get_status($process);

                if (!$status['running']) {
                    break;
                }

                if (microtime(true) >= $deadline) {
                    proc_terminate($process);
                    $this->fail('Sale worker did not complete within 15 seconds: ' . $error);
                }

                usleep(1000);
            }

            $output .= stream_get_contents($pipes[1]);
            $error .= stream_get_contents($pipes[2]);
            $this->assertSame(0, $status['exitcode'], $error);
            $this->assertSame('0', trim($output), $error);
            $this->assertEqualsWithDelta(80.00, $this->getGiftcardValue($giftcardNumber), 0.001);
            $this->assertSame(COMPLETED, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
            $this->assertSame(1, $db->table('sales_payments')->where('sale_id', $saleId)->countAllResults());
        } finally {
            if ($otherConnection->transDepth > 0) {
                $otherConnection->transRollback();
            }

            $otherConnection->close();

            if (is_resource($process) && proc_get_status($process)['running']) {
                proc_terminate($process);
            }

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            if (is_resource($process)) {
                proc_close($process);
            }

            foreach ([$argsFile, $readyFile, $goFile] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testSaveValue_CommitsValidSaleOnSameConnectionAfterRejectedSave(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test completed sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);

        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test rejected sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(-1, $result);

        $db = Database::connect($this->DBGroup);
        $this->assertSame(0, $db->transDepth);
        $newSaleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale after rejected save',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $newSaleId);
        $this->assertNotSame($saleId, $newSaleId);
        $this->assertSame(0, $db->transDepth);
        $otherConnection = Database::connect($this->DBGroup, false);

        try {
            $committedSale = $otherConnection->table('sales')->where('sale_id', $newSaleId)->get()->getRowArray();
            $this->assertNotNull($committedSale);
            $this->assertSame($newSaleId, (int) $committedSale['sale_id']);
            $this->assertSame(COMPLETED, (int) $committedSale['sale_status']);
        } finally {
            $otherConnection->transRollback();
            $otherConnection->close();
        }
    }

    public function testSaveValueSucceedsWithSufficientGiftcardBalance(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(100.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => 60.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(40.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testSaveValueDoesNotMatchGiftcardSinkOnSubstringOnly(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(100.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => 'Foo ' . lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => 60.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testSaveValueReturnsInsufficientGiftcardBalanceSentinel(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(50.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $salesCountBefore = $this->countSalesRows();

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => 60.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(INSUFFICIENT_GIFTCARD_BALANCE, $result);
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);
        $this->assertSame($salesCountBefore, $this->countSalesRows());
    }

    public function testSaveValueReturnsInsufficientRewardPointsSentinel(): void
    {
        $employeeId = $this->createEmployee();
        $customerId = $this->createCustomerWithPoints(20);
        $itemId     = $this->createTestItem(HAS_NO_STOCK);

        $salesCountBefore = $this->countSalesRows();

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.rewards'),
                'payment_amount'  => 40.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            $customerId,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(INSUFFICIENT_REWARD_POINTS, $result);
        $this->assertSame(20, $this->getCustomerPoints($customerId));
        $this->assertSame($salesCountBefore, $this->countSalesRows());
    }

    public function testSaveValueRejectsNegativeRewardPointsPaymentOnSale(): void
    {
        $employeeId = $this->createEmployee();
        $customerId = $this->createCustomerWithPoints(10);
        $itemId     = $this->createTestItem(HAS_NO_STOCK);

        $salesCountBefore = $this->countSalesRows();

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 20.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.rewards'),
                'payment_amount'  => -1000.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            $customerId,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(INSUFFICIENT_REWARD_POINTS, $result);
        $this->assertSame(10, $this->getCustomerPoints($customerId));
        $this->assertSame($salesCountBefore, $this->countSalesRows());
    }

    public function testSaveValueAcceptsNegativeRewardPointsPaymentOnReturn(): void
    {
        $employeeId = $this->createEmployee();
        $customerId = $this->createCustomerWithPoints(10);
        $itemId     = $this->createTestItem(HAS_NO_STOCK);

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, -1, 20.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.rewards'),
                'payment_amount'  => -20.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            $customerId,
            $employeeId,
            'test return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertNotSame(INSUFFICIENT_REWARD_POINTS, $result);
        $this->assertSame(30, $this->getCustomerPoints($customerId));
    }

    public function testSaveValueDecrementsStockOnCompletedSale(): void
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_STOCK);

        \Config\Database::connect()->table('item_quantities')->insert([
            'item_id'     => $itemId,
            'location_id' => self::LOCATION_ID,
            'quantity'    => 10,
        ]);

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 3, 5.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => 15.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(7.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);
    }

    public function testSaveValueDecrementsStockOnCompletedSaleWhenNoQuantityRowExists(): void
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_STOCK);

        // Deliberately no item_quantities row inserted for this item/location.

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 3, 5.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => 15.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(-3.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);
    }

    public function testDeleteRestoresStockOnCanceledSale(): void
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_STOCK);

        \Config\Database::connect()->table('item_quantities')->insert([
            'item_id'     => $itemId,
            'location_id' => self::LOCATION_ID,
            'quantity'    => 10,
        ]);

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 3, 5.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => 15.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(7.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);

        $deleteResult = $saleModel->delete($saleId, false, true, $employeeId);

        $this->assertTrue($deleteResult);
        $this->assertEqualsWithDelta(10.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);
    }

    public function testGetInfo_CountsCashRoundingOncePerSale(): void
    {
        $roundedDown = $this->createSaleRoundedDown();
        $roundedUp   = $this->createSaleRoundedUp();

        $this->assertSaleAmounts('12.30', '12.30', '0.00', $this->getSaleInfo($roundedDown));
        $this->assertSaleAmounts('10.00', '10.00', '0.00', $this->getSaleInfo($roundedUp));
    }

    public function testGetInfo_CountsCashRoundingOnceWithSeveralPayments(): void
    {
        $saleId = $this->createSaleWithLines($this->saleLines(['2.50', '3.20', '6.62']), [
            lang('Sales.cash')            => '5.00',
            lang('Sales.credit')          => '7.30',
            lang('Sales.cash_adjustment') => '-0.02',
        ]);

        $this->assertSaleAmounts('12.30', '12.30', '0.00', $this->getSaleInfo($saleId));
    }

    public function testGetInfo_CountsCashRoundingOnceOnReturn(): void
    {
        $saleId = $this->createSaleWithLines($this->saleLines(['2.50', '3.20', '6.62'], '-1'), [
            lang('Sales.cash')            => '-12.30',
            lang('Sales.cash_adjustment') => '0.02',
        ], ['sale_type' => SALE_TYPE_RETURN]);

        $this->assertSaleAmounts('-12.30', '-12.30', '0.00', $this->getSaleInfo($saleId));
    }

    public function testGetInfo_KeepsTotalOfSuspendedQuoteWithoutPayments(): void
    {
        $saleId = $this->createSaleWithLines($this->saleLines(['5.00', '2.32']), [], [
            'sale_type'   => SALE_TYPE_QUOTE,
            'sale_status' => SUSPENDED,
        ]);

        $info = $this->getSaleInfo($saleId);

        $this->assertSame('7.32', $this->money($info['amount_due']));
        $this->assertSame('0.00', $this->money($info['amount_tendered']));
    }

    public function testGetInfo_RoundsTheFixedDiscountOfALine(): void
    {
        $saleId = $this->createSaleWithFixedDiscount();

        $this->assertSaleAmounts('14.62', '14.62', '0.00', $this->getSaleInfo($saleId));
    }

    public function testSearch_CountsCashRoundingOncePerSale(): void
    {
        $roundedDown = $this->createSaleRoundedDown();
        $roundedUp   = $this->createSaleRoundedUp();
        $cardOnly    = $this->createSaleWithLines($this->saleLines(['5.00', '2.77']), [lang('Sales.credit') => '7.77']);

        $rows = array_column(model(Sale::class)->search('', [
            'sale_type'          => 'all',
            'location_id'        => 'all',
            'start_date'         => '2001-01-01',
            'end_date'           => '2001-01-31',
            'only_cash'          => false,
            'only_due'           => false,
            'only_check'         => false,
            'selected_customer'  => false,
            'only_creditcard'    => false,
            'only_debit'         => false,
            'only_bank_transfer' => false,
            'only_wallet'        => false,
            'only_invoices'      => false,
            'is_valid_receipt'   => false,
        ])->getResultArray(), null, 'sale_id');

        $this->assertCount(3, $rows);
        $this->assertSaleAmounts('12.30', '12.30', '0.00', $rows[$roundedDown]);
        $this->assertSaleAmounts('10.00', '10.00', '0.00', $rows[$roundedUp]);
        $this->assertSaleAmounts('7.77', '7.77', '0.00', $rows[$cardOnly]);
        // 12.30 less five items at a cost of 1.00
        $this->assertSame('7.30', $this->money($rows[$roundedDown]['profit']));
    }

    public function testSearch_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createSaleWithFixedDiscount();

        $sale = model(Sale::class)->search('', [
            'sale_type'          => 'all',
            'location_id'        => 'all',
            'start_date'         => '2001-01-01',
            'end_date'           => '2001-01-31',
            'only_cash'          => false,
            'only_due'           => false,
            'only_check'         => false,
            'selected_customer'  => false,
            'only_creditcard'    => false,
            'only_debit'         => false,
            'only_bank_transfer' => false,
            'only_wallet'        => false,
            'only_invoices'      => false,
            'is_valid_receipt'   => false,
        ])->getRowArray();

        $this->assertSaleAmounts('14.62', '14.62', '0.00', $sale);
    }

    public function testCreateTempTable_PutsCashRoundingOnFirstLineOfSale(): void
    {
        $roundedDown = $this->createSaleRoundedDown();
        $roundedUp   = $this->createSaleRoundedUp();

        model(Sale::class)->create_temp_table(['start_date' => '2001-01-01', 'end_date' => '2001-01-31']);

        $this->assertSame(['2.48', '3.20', '1.42', '4.10', '1.10'], $this->getTempTableColumn($roundedDown, 'total'));
        $this->assertSame(['2.48', '3.20', '1.42', '4.10', '1.10'], $this->getTempTableColumn($roundedDown, 'subtotal'));
        $this->assertSame(['1.48', '2.20', '0.42', '3.10', '0.10'], $this->getTempTableColumn($roundedDown, 'profit'));
        $this->assertSame(['4.01', '3.50', '2.49'], $this->getTempTableColumn($roundedUp, 'total'));
    }

    public function testCreateTempTable_PutsCashRoundingOnFirstLineWhenTaxIsIncluded(): void
    {
        config(OSPOS::class)->settings['tax_included'] = '1';
        $saleId = $this->createSaleRoundedDown();

        model(Sale::class)->create_temp_table(['start_date' => '2001-01-01', 'end_date' => '2001-01-31']);

        $this->assertSame(['2.48', '3.20', '1.42', '4.10', '1.10'], $this->getTempTableColumn($saleId, 'total'));
    }

    public function testCreateTempTable_RoundsTheFixedDiscountOfALine(): void
    {
        $saleId = $this->createSaleWithFixedDiscount();

        model(Sale::class)->create_temp_table(['start_date' => '2001-01-01', 'end_date' => '2001-01-31']);

        $this->assertSame(['14.62'], $this->getTempTableColumn($saleId, 'total'));
    }

    public function testCreateTempTable_PutsTheRoundingOfTheSumOnFirstLineOfSale(): void
    {
        // 0.014 + 0.014 = 0.028, and 0.016 + 0.016 = 0.032
        $up   = $this->createSaleWithLines($this->saleLines(['0.14', '0.14'], '0.1'), []);
        $down = $this->createSaleWithLines($this->saleLines(['0.16', '0.16'], '0.1'), []);

        model(Sale::class)->create_temp_table(['start_date' => '2001-01-01', 'end_date' => '2001-01-31']);

        $this->assertSame(['0.02', '0.01'], $this->getTempTableColumn($up, 'total'));
        $this->assertSame(['0.02', '0.01'], $this->getTempTableColumn($up, 'subtotal'));
        $this->assertSame(['0.01', '0.02'], $this->getTempTableColumn($down, 'total'));
    }

    public function testCreateTempTable_AddsTheRoundingOfTheSumToTheCashRounding(): void
    {
        config(OSPOS::class)->settings['tax_included'] = '1';
        // 0.03 paid with 0.05 cash
        $saleId = $this->createSaleWithLines($this->saleLines(['0.14', '0.14'], '0.1'), [
            lang('Sales.cash')            => '0.05',
            lang('Sales.cash_adjustment') => '0.02',
        ]);

        model(Sale::class)->create_temp_table(['start_date' => '2001-01-01', 'end_date' => '2001-01-31']);

        $this->assertSame(['0.04', '0.01'], $this->getTempTableColumn($saleId, 'total'));
    }

    /**
     * 1.5 x 10.00 = 15.00, less 1.5 x 0.25 = 0.375, which the cart rounds to 0.38.
     */
    private function createSaleWithFixedDiscount(): int
    {
        return $this->createSaleWithLines([
            1 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '1.5', 'item_unit_price' => '10.00', 'discount' => '0.25'],
        ], [lang('Sales.cash') => '14.62']);
    }

    /**
     * 12.32 paid with 12.30 cash. The lines start at 3, as when the first two were removed from the cart.
     */
    private function createSaleRoundedDown(): int
    {
        return $this->createSaleWithLines($this->saleLines(['2.50', '3.20', '1.42', '4.10', '1.10'], '1', 3), [
            lang('Sales.cash')            => '12.30',
            lang('Sales.cash_adjustment') => '-0.02',
        ]);
    }

    /**
     * 9.99 paid with 10.00 cash.
     */
    private function createSaleRoundedUp(): int
    {
        return $this->createSaleWithLines($this->saleLines(['4.00', '3.50', '2.49']), [
            lang('Sales.cash')            => '10.00',
            lang('Sales.cash_adjustment') => '0.01',
        ]);
    }

    /**
     * @param list<string> $prices
     *
     * @return array<int, array<string, mixed>>
     */
    private function saleLines(array $prices, string $quantity = '1', int $firstLine = 1): array
    {
        $lines = [];

        foreach ($prices as $index => $price) {
            $lines[$firstLine + $index] = [
                'item_id'            => $this->createTestItem(),
                'item_unit_price'    => $price,
                'quantity_purchased' => $quantity,
            ];
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSaleInfo(int $saleId): array
    {
        $this->dropSaleTempTables();

        return model(Sale::class)->getInfo($saleId)->getRowArray();
    }

    /**
     * @return list<string>
     */
    private function getTempTableColumn(int $saleId, string $column): array
    {
        $rows = Database::connect()->table('sales_items_temp')
            ->select($column)
            ->where('sale_id', $saleId)
            ->orderBy('line')
            ->get()
            ->getResultArray();

        return array_map($this->money(...), array_column($rows, $column));
    }

    /**
     * @param array<string, mixed> $sale
     */
    private function assertSaleAmounts(string $amountDue, string $amountTendered, string $changeDue, array $sale): void
    {
        $this->assertSame(
            [$amountDue, $amountTendered, $changeDue],
            [$this->money($sale['amount_due']), $this->money($sale['amount_tendered']), $this->money($sale['change_due'])],
        );
    }

    private function money(string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    public function testGetAllSuspended_ReturnsEmptyArrayWhenQueryFails(): void
    {
        $model = $this->modelWithFailingQuery(Sale::class);

        // Exercises both the NEW_ENTRY branch and the customer-id branch.
        $this->assertSame([], $model->get_all_suspended());
        $this->assertSame([], $model->get_all_suspended(NEW_ENTRY));
        $this->assertSame([], $model->get_all_suspended(123));
    }

    public function testSaveValueReturnCreditsGiftcardOnCompleted(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(50.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 30.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => -30.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(80.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testSaveValueReturnSkipsGiftcardCreditOnSuspended(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(50.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $saleModel  = model(Sale::class);
        $saleStatus = (string) SUSPENDED;
        $items      = $this->buildCartLine($itemId, 1, 30.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => -30.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    private function saveGiftcardSale(int $saleId, int $status, int $giftcardNumber, float $amount, int $saleType = SALE_TYPE_POS): int
    {
        $saleStatus = (string) $status;
        $items      = $this->buildCartLine($this->createTestItem(HAS_NO_STOCK), 1, $amount);
        $payments   = [
            [
                'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => $amount,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        return model(Sale::class)->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $this->createEmployee(),
            'test gift card sale',
            null,
            null,
            null,
            $saleType,
            $payments,
            null,
            $salesTaxes,
        );
    }

    public function testSaveValue_KeepsGiftcardBalanceWhenSaleIsSuspendedAndCanceled(): void
    {
        $giftcardNumber = $this->createGiftcard(50.00);

        $saleId = $this->saveGiftcardSale(NEW_ENTRY, SUSPENDED, $giftcardNumber, 30.00);

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);

        $this->assertSame($saleId, $this->saveGiftcardSale($saleId, SUSPENDED, $giftcardNumber, 30.00));
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);

        $this->assertTrue(model(Sale::class)->cancelSuspendedSale($saleId));
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testSaveValue_KeepsGiftcardBalanceForQuoteAndWorkOrder(): void
    {
        $giftcardNumber = $this->createGiftcard(50.00);

        foreach ([SALE_TYPE_QUOTE, SALE_TYPE_WORK_ORDER] as $saleType) {
            $this->assertGreaterThan(0, $this->saveGiftcardSale(NEW_ENTRY, SUSPENDED, $giftcardNumber, 30.00, $saleType));
            $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);
        }
    }

    public function testSaveValue_ChargesGiftcardOnceWhenSuspendedSaleIsCompleted(): void
    {
        $giftcardNumber = $this->createGiftcard(30.00);

        $saleId = $this->saveGiftcardSale(NEW_ENTRY, SUSPENDED, $giftcardNumber, 30.00);

        $this->assertGreaterThan(0, $saleId);
        $this->assertSame($saleId, $this->saveGiftcardSale($saleId, COMPLETED, $giftcardNumber, 30.00));
        $this->assertEqualsWithDelta(0.00, $this->getGiftcardValue($giftcardNumber), 0.001);
        $this->assertSame(COMPLETED, model(Sale::class)->getSaleStatus($saleId));
    }

    public function testSaveValue_RejectsCompletingSuspendedSaleWhenGiftcardWasSpentElsewhere(): void
    {
        $giftcardNumber = $this->createGiftcard(50.00);
        $saleModel      = model(Sale::class);

        $saleId = $this->saveGiftcardSale(NEW_ENTRY, SUSPENDED, $giftcardNumber, 30.00);

        $this->assertGreaterThan(0, $saleId);
        $this->assertGreaterThan(0, $this->saveGiftcardSale(NEW_ENTRY, COMPLETED, $giftcardNumber, 40.00));
        $this->assertSame(INSUFFICIENT_GIFTCARD_BALANCE, $this->saveGiftcardSale($saleId, COMPLETED, $giftcardNumber, 30.00));
        $this->assertEqualsWithDelta(10.00, $this->getGiftcardValue($giftcardNumber), 0.001);
        $this->assertSame(SUSPENDED, $saleModel->getSaleStatus($saleId));
        $this->assertCount(1, $saleModel->getSalePayments($saleId)->getResultArray());
    }

    public function testSaveValueReturnRejectsEmptyGiftcardNumber(): void
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_NO_STOCK);

        $salesCountBefore = $this->countSalesRows();

        $saleModel  = model(Sale::class);
        $saleStatus = (string) COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 30.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.giftcard') . ':',
                'payment_amount'  => -30.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test return no card',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(INSUFFICIENT_GIFTCARD_BALANCE, $result);
        $this->assertSame($salesCountBefore, $this->countSalesRows());
    }

    private function saveRewardsSale(int $saleStatus, int $customerId, float $price, float $tendered, ?string $paymentType = null): int
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_NO_STOCK);
        $status     = (string) $saleStatus;
        $items      = $this->buildCartLine($itemId, 1, $price);
        $payments   = [
            0 => [
                'payment_type'    => $paymentType ?? lang('Sales.check'),
                'payment_amount'  => $tendered,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $settings = &config(OSPOS::class)->settings;
        $previous = $settings['customer_reward_enable'] ?? 0;
        $settings['customer_reward_enable'] = 1;

        try {
            return model(Sale::class)->save_value(
                NEW_ENTRY,
                $status,
                $items,
                $customerId,
                $employeeId,
                'rewards sale',
                null,
                null,
                null,
                SALE_TYPE_POS,
                $payments,
                null,
                $salesTaxes
            );
        } finally {
            $settings['customer_reward_enable'] = $previous;
        }
    }

    private function createRewardsPackageCustomer(): int
    {
        $db         = Database::connect();
        $customerId = $this->createCustomerWithPoints(0);

        $db->table('customers_packages')->insert([
            'package_name'   => 'Rewards ' . uniqid(),
            'points_percent' => 10,
            'deleted'        => 0,
        ]);
        $db->table('customers')->where('person_id', $customerId)->update(['package_id' => (int) $db->insertID()]);

        return $customerId;
    }

    public function testSaveValue_SuspendedSaleDoesNotEarnRewardPoints(): void
    {
        $customerId = $this->createRewardsPackageCustomer();

        $result = $this->saveRewardsSale(SUSPENDED, $customerId, 10.00, 100000.00);

        $this->assertGreaterThan(0, $result);
        $this->assertSame(0, $this->getCustomerPoints($customerId), 'suspending must not mint reward points');
    }

    public function testSaveValue_CompletedSaleEarnsRewardPoints(): void
    {
        $customerId = $this->createRewardsPackageCustomer();

        $result = $this->saveRewardsSale(COMPLETED, $customerId, 10.00, 10.00);

        $this->assertGreaterThan(0, $result);
        $this->assertSame(1, $this->getCustomerPoints($customerId));
    }

    private function countSalePayments(int $saleId): int
    {
        return Database::connect()->table('sales_payments')
            ->where('sale_id', $saleId)
            ->countAllResults();
    }

    public function testSaveValue_SuspendedSaleDoesNotDeductRewardPoints(): void
    {
        $customerId = $this->createCustomerWithPoints(100);

        $result = $this->saveRewardsSale(SUSPENDED, $customerId, 10.00, 40.00, lang('Sales.rewards'));

        $this->assertGreaterThan(0, $result);
        $this->assertSame(100, $this->getCustomerPoints($customerId), 'suspending must not deduct reward points');
        $this->assertSame(1, $this->countSalePayments($result), 'the tender must still be recorded');
    }

    public function testSaveValue_CompletedSaleDeductsRewardPoints(): void
    {
        $customerId = $this->createCustomerWithPoints(100);

        $result = $this->saveRewardsSale(COMPLETED, $customerId, 10.00, 40.00, lang('Sales.rewards'));

        $this->assertGreaterThan(0, $result);
        $this->assertSame(60, $this->getCustomerPoints($customerId));
    }
}
