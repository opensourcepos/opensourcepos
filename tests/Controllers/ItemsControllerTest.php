<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Controllers\Items;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Config;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\OSPOS;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Inventory;
use App\Models\Item_taxes;
use App\Models\Attribute;
use App\Models\Stock_location;
use App\Models\Supplier;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;

class ItemsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;
    use EmployeeFixtureTrait;
    use ItemFixtureTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected $item;
    protected $item_quantity;
    protected $inventory;
    protected $item_taxes;
    protected $attribute;
    protected $stock_location;
    protected $supplier;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        config(OSPOS::class)->update_settings();

        helper('importfile');
        helper('attribute');

        $this->item = model(Item::class);
        $this->item_quantity = model(Item_quantity::class);
        $this->inventory = model(Inventory::class);
        $this->item_taxes = model(Item_taxes::class);
        $this->attribute = model(Attribute::class);
        $this->stock_location = model(Stock_location::class);
        $this->supplier = model(Supplier::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    protected function createItemsEmployee(): int
    {
        $personId = $this->createEmployee();

        $db = Config::connect($this->DBGroup);
        $db->table('grants')->insertBatch([
            ['person_id' => $personId, 'permission_id' => 'items', 'menu_group' => 'home'],
            ['person_id' => $personId, 'permission_id' => 'items_stock', 'menu_group' => 'home'],
        ]);

        return $personId;
    }

    protected function loginAsItemsEmployee(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    // Headers (Content-Disposition etc.) are only built in DownloadResponse::send(),
    // which the test harness never calls; force it so header assertions work.
    // getBody() is also empty for DownloadResponse - its content lives in the
    // private $binary property.
    protected function downloadResponseBody(ResponseInterface $response): string
    {
        if ($response instanceof DownloadResponse) {
            $response->buildHeaders();

            $reflection = new ReflectionProperty($response, 'binary');
            $reflection->setAccessible(true);

            return (string) $reflection->getValue($response);
        }

        return (string) $response->getBody();
    }

    protected function baseItemPostData(): array
    {
        return [
            'name'          => 'Test Item ' . uniqid(),
            'category'      => 'Test Category',
            'description'   => 'Test Item',
            'cost_price'    => '1.00',
            'unit_price'    => '5.00',
            'reorder_level' => '0',
            'receiving_quantity' => '0',
            'quantity_1'    => '0',
            'item_type'     => (string) ITEM,
            'tax_percents'  => ['5'],
        ];
    }

    /**
     * Regression test: `tax_names[]` containing `<`/`>`
     * (the stored-XSS vector) must be rejected by postSave.
     */
    public function testPostSaveRejectsMaliciousTaxName(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $postData = $this->baseItemPostData();
        $postData['tax_names'] = ['<svg onload=alert(1)>'];

        $response = $this->post('/items/save', $postData);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    /**
     * Legitimate unicode tax names must not be rejected by the XSS guard.
     */
    public function testPostSaveAcceptsUnicodeTaxName(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $postData = $this->baseItemPostData();
        $postData['tax_names'] = ["Impôt, incl."];

        $response = $this->post('/items/save', $postData);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    /**
     * Apostrophes are common in real tax names (e.g. possessives) and must not be rejected.
     */
    public function testPostSaveAcceptsApostropheInTaxName(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $postData = $this->baseItemPostData();
        $postData['tax_names'] = ["O'Brien's Tax"];

        $response = $this->post('/items/save', $postData);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testPostBulkUpdateRejectsMaliciousTaxName(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $response = $this->post('/items/bulkupdate', [
            'item_ids'     => '1',
            'tax_names'    => ['<svg onload=alert(1)>'],
            'tax_percents' => ['5'],
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testPostBulkUpdateAcceptsUnicodeTaxName(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $response = $this->post('/items/bulkupdate', [
            'item_ids'     => '1',
            'tax_names'    => ["Impôt, incl."],
            'tax_percents' => ['5'],
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    /**
     * Regression test: a negative tax percent must be
     * rejected by postSave so it can never be persisted to items_taxes.
     */
    public function testPostSave_RejectsNegativeTaxPercent(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $postData = $this->baseItemPostData();
        $postData['tax_names'] = ['VAT'];
        $postData['tax_percents'] = ['-200'];

        $response = $this->post('/items/save', $postData);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    /**
     * Boundary: a zero tax percent is valid (>= 0) and must not be rejected.
     */
    public function testPostSave_AcceptsZeroTaxPercent(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $postData = $this->baseItemPostData();
        $postData['tax_names'] = ['VAT'];
        $postData['tax_percents'] = ['0'];

        $response = $this->post('/items/save', $postData);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    /**
     * Regression test: a negative tax percent must be
     * rejected by postBulkUpdate so it can never be persisted.
     */
    public function testPostBulkUpdate_RejectsNegativeTaxPercent(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $response = $this->post('/items/bulkupdate', [
            'item_ids'     => '1',
            'tax_names'    => ['VAT'],
            'tax_percents' => ['-50'],
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    /**
     * Regression test: a CSV row with a negative Tax N Percent must be
     * rejected by save_tax_data (not silently dropped), so postImportCsvFile
     * fails the row instead of importing the item without its tax.
     */
    public function testSaveTaxData_RejectsNegativePercent(): void
    {
        $controller = (new ReflectionClass(Items::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, 'save_tax_data');
        $method->setAccessible(true);

        $row = [
            'Tax 1 Name'    => 'VAT',
            'Tax 1 Percent' => '-5',
            'Tax 2 Name'    => '',
            'Tax 2 Percent' => '',
        ];

        $this->assertFalse($method->invoke($controller, $row, ['item_id' => 1]));
    }

    /**
     * Regression test: an attribute definition whose
     * `definition_name` contains HTML must be entity-escaped when rendered in the
     * items attributes dropdown, not emitted as a live (executable) tag.
     */
    public function testGetAttributesEscapesMaliciousDefinitionName(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $payload = '<img src=x onerror=alert(1)>';

        $definitionData = [
            'definition_name' => $payload,
            'definition_type' => TEXT,
            'definition_flags' => 0,
            'deleted'         => 0,
        ];
        $this->assertTrue($this->attribute->saveDefinition($definitionData));
        $this->assertNotEmpty($definitionData['definition_id']);

        $response = $this->get('/items/attributes/1');
        $output = (string) $response->getBody();

        // A live, unescaped tag in the dropdown label is the stored-XSS sink.
        $this->assertStringNotContainsString($payload, $output);
        // The payload must be present only in entity-escaped form.
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $output);
    }

    public function testGenerateCsvHeaderBasic(): void
    {
        $stockLocations = ['Warehouse'];
        $attributes = [];

        $csv = generateImportItemsCsv($stockLocations, $attributes);

        $this->assertStringContainsString('Id,Barcode,"Item Name"', $csv);
        $this->assertStringContainsString('Category,"Supplier ID"', $csv);
        $this->assertStringContainsString('"Cost Price","Unit Price"', $csv);
        $this->assertStringContainsString('"Tax 1 Name","Tax 1 Percent"', $csv);
        $this->assertStringContainsString('"Tax 2 Name","Tax 2 Percent"', $csv);
        $this->assertStringContainsString('"Reorder Level"', $csv);
        $this->assertStringContainsString('Description,"Allow Alt Description"', $csv);
        $this->assertStringContainsString('"Item has Serial Number"', $csv);
        $this->assertStringContainsString('Image,HSN', $csv);
        $this->assertStringContainsString('"location_Warehouse"', $csv);
        $this->assertStringContainsString("\xEF\xBB\xBF", $csv);
    }

    public function testGenerateCsvHeaderMultipleLocations(): void
    {
        $stockLocations = ['Warehouse', 'Store', 'Backroom'];
        $attributes = [];

        $csv = generateImportItemsCsv($stockLocations, $attributes);

        $this->assertStringContainsString('"location_Warehouse"', $csv);
        $this->assertStringContainsString('"location_Store"', $csv);
        $this->assertStringContainsString('"location_Backroom"', $csv);
    }

    public function testGenerateCsvHeaderWithAttributes(): void
    {
        $stockLocations = ['Warehouse'];
        $attributes = ['Color', 'Size', 'Weight'];

        $csv = generateImportItemsCsv($stockLocations, $attributes);

        $this->assertStringContainsString('"attribute_Color"', $csv);
        $this->assertStringContainsString('"attribute_Size"', $csv);
        $this->assertStringContainsString('"attribute_Weight"', $csv);
    }

    public function testGenerateStockLocationHeaders(): void
    {
        $locations = ['Warehouse', 'Store'];

        $headers = generateStockLocationHeaders($locations);

        $this->assertEquals(',"location_Warehouse","location_Store"', $headers);
    }

    public function testGenerateAttributeHeaders(): void
    {
        $attributes = ['Color', 'Size'];

        $headers = generateAttributeHeaders($attributes);

        $this->assertEquals(',"attribute_Color","attribute_Size"', $headers);
    }

    public function testGenerateAttributeHeadersRemovesNegativeOneIndex(): void
    {
        $attributes = [-1 => 'None', 'Color' => 'Color'];
        unset($attributes[-1]);

        $headers = generateAttributeHeaders($attributes);

        $this->assertStringContainsString('"attribute_Color"', $headers);
    }

    public function testGetCsvFileBasic(): void
    {
        $csvContent = "Id,Barcode,\"Item Name\",Category,\"Supplier ID\",\"Cost Price\",\"Unit Price\",\"Tax 1 Name\",\"Tax 1 Percent\",\"Tax 2 Name\",\"Tax 2 Percent\",\"Reorder Level\",Description,\"Allow Alt Description\",\"Item has Serial Number\",Image,HSN\n";
        $csvContent .= ",ITEM001,Test Item,Electronics,1,10.00,15.00,,,,,5,Test Description,0,0,,HSN001\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);

        $this->assertCount(1, $rows);
        $this->assertEquals('', $rows[0]['Id']);
        $this->assertEquals('ITEM001', $rows[0]['Barcode']);
        $this->assertEquals('Test Item', $rows[0]['Item Name']);
        $this->assertEquals('Electronics', $rows[0]['Category']);

        unlink($tempFile);
    }

    public function testGetCsvFileWithBom(): void
    {
        $bom = pack('CCC', 0xef, 0xbb, 0xbf);
        $csvContent = $bom . "Id,\"Item Name\",Category\n";
        $csvContent .= "1,Test Item,Electronics\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_bom_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);

        $this->assertCount(1, $rows);
        $this->assertEquals('1', $rows[0]['Id']);
        $this->assertEquals('Test Item', $rows[0]['Item Name']);

        unlink($tempFile);
    }

    public function testGetCsvFileMultipleRows(): void
    {
        $csvContent = "Id,\"Item Name\",Category\n";
        $csvContent .= "1,Item One,Cat A\n";
        $csvContent .= "2,Item Two,Cat B\n";
        $csvContent .= "3,Item Three,Cat C\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_multi_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);

        $this->assertCount(3, $rows);
        $this->assertEquals('Item One', $rows[0]['Item Name']);
        $this->assertEquals('Item Two', $rows[1]['Item Name']);
        $this->assertEquals('Item Three', $rows[2]['Item Name']);

        unlink($tempFile);
    }

    public function testRequiredHeadersDetectedForTemplate(): void
    {
        $csvContent = 'Id,Barcode,"Item Name",Category,"Supplier ID","Cost Price","Unit Price","Tax 1 Name","Tax 1 Percent","Tax 2 Name","Tax 2 Percent","Reorder Level",Description,"Allow Alt Description","Item has Serial Number",Image,HSN' . "\n";
        $csvContent .= ",ITEM001,Test Item,Electronics,1,10.00,15.00,,,,,5,Test Description,0,0,,HSN001\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_headers_ok_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);

        $this->assertTrue(csvImportHasRequiredItemHeaders($rows, [], []));

        unlink($tempFile);
    }

    public function testMissingIdHeaderIsRejected(): void
    {
        $csvContent = "Barcode,\"Item Name\",Category\n";
        $csvContent .= "ITEM001,Test Item,Electronics\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_headers_bad_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);

        $this->assertFalse(csvImportHasRequiredItemHeaders($rows, [], []));

        unlink($tempFile);
    }

    public function testMissingSupplierIdHeaderIsRejected(): void
    {
        $csvContent = 'Id,Barcode,"Item Name",Category,"Cost Price","Unit Price","Tax 1 Name","Tax 1 Percent","Tax 2 Name","Tax 2 Percent","Reorder Level",Description,"Allow Alt Description","Item has Serial Number",Image,HSN' . "\n";
        $csvContent .= ",ITEM001,Test Item,Electronics,10.00,15.00,,,,,5,Test Description,0,0,,HSN001\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_headers_no_supplier_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);

        $this->assertFalse(csvImportHasRequiredItemHeaders($rows, [], []));

        unlink($tempFile);
    }

    public function testMissingAttributeColumnIsRejected(): void
    {
        $csvContent = 'Id,Barcode,"Item Name",Category,"Supplier ID","Cost Price","Unit Price","Tax 1 Name","Tax 1 Percent","Tax 2 Name","Tax 2 Percent","Reorder Level",Description,"Allow Alt Description","Item has Serial Number",Image,HSN,"location_Warehouse"' . "\n";
        $csvContent .= ",ITEM001,Test Item,Electronics,1,10.00,15.00,,,,,5,Test Description,0,0,,HSN001,100\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_headers_no_attribute_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);

        $this->assertFalse(csvImportHasRequiredItemHeaders($rows, ['Warehouse'], ['Color']));

        unlink($tempFile);
    }

    public function testEmptyCsvHasNoRequiredHeaders(): void
    {
        $this->assertFalse(csvImportHasRequiredItemHeaders([], [], []));
    }

    public function testBomExists(): void
    {
        $bom = pack('CCC', 0xef, 0xbb, 0xbf);
        $contentWithBom = $bom . "test content";

        $tempFile = tempnam(sys_get_temp_dir(), 'bom_test_');
        file_put_contents($tempFile, $contentWithBom);

        $handle = fopen($tempFile, 'r');
        $result = bomExists($handle);
        fclose($handle);

        $this->assertTrue($result);
        unlink($tempFile);
    }

    public function testBomNotExists(): void
    {
        $contentWithoutBom = "test content without BOM";

        $tempFile = tempnam(sys_get_temp_dir(), 'no_bom_test_');
        file_put_contents($tempFile, $contentWithoutBom);

        $handle = fopen($tempFile, 'r');
        $result = bomExists($handle);
        fclose($handle);

        $this->assertFalse($result);
        unlink($tempFile);
    }

    public function testImportItemBasicFields(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'CSV Imported Item',
            'description' => 'Description from CSV',
            'category' => 'Electronics',
            'cost_price' => 10.50,
            'unit_price' => 25.99,
            'reorder_level' => 5,
            'supplier_id' => null,
            'item_number' => 'CSV-ITEM-001',
            'allow_alt_description' => 0,
            'is_serialized' => 0,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $row = $this->db->table('items')
            ->where('item_number', $itemData['item_number'])
            ->get()
            ->getRow();

        $this->assertNotNull($row);
        $this->assertIsInt((int) $row->item_id);
        $this->assertGreaterThan(0, (int) $row->item_id);

        $savedItem = $this->item->getInfo((int) $row->item_id);
        $this->assertEquals('CSV Imported Item', $savedItem->name);
        $this->assertEquals('Description from CSV', $savedItem->description);
        $this->assertEquals('Electronics', $savedItem->category);
        $this->assertSame(10.50, (float) $savedItem->cost_price);
        $this->assertSame(25.99, (float) $savedItem->unit_price);
    }

    public function testImportItemWithQuantity(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Item With Quantity',
            'category' => 'Test Category',
            'cost_price' => 5.00,
            'unit_price' => 10.00,
            'reorder_level' => 2,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $locationId = 1;
        $quantity = 100;

        $itemQuantityData = [
            'item_id' => $itemData['item_id'],
            'location_id' => $locationId,
            'quantity' => $quantity
        ];

        $result = $this->item_quantity->save_value($itemQuantityData, $itemData['item_id'], $locationId);
        $this->assertTrue($result);

        $savedQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $locationId);
        $this->assertEquals($quantity, $savedQuantity->quantity);
    }

    public function testImportItemCreatesInventoryRecord(): void
    {
        $itemData = [
            'item_id' => null,
            'item_number' => '1234567890',
            'name' => 'Item With Inventory',
            'category' => 'Test',
            'cost_price' => 5.00,
            'unit_price' => 10.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $inventoryData = [
            'trans_inventory' => 50,
            'trans_items' => $itemData['item_id'],
            'trans_location' => 1,
            'trans_comment' => 'CSV Import',
            'trans_user' => 1
        ];

        $transId = $this->inventory->insert($inventoryData);

        $this->assertIsInt($transId);
        $this->assertGreaterThan(0, $transId);

        $inventoryRecords = $this->inventory->get_inventory_data_for_item($itemData['item_id'], 1);
        $this->assertGreaterThanOrEqual(1, $inventoryRecords->getNumRows());

        $otherLocationRecords = $this->inventory->get_inventory_data_for_item($itemData['item_id'], 2);
        $this->assertSame(0, $otherLocationRecords->getNumRows());
    }

    public function testImportItemWithTaxes(): void
    {
        $itemData = [
            'item_id' => null,
            'item_number' => '1234567890',
            'name' => 'Taxable Item',
            'category' => 'Test',
            'cost_price' => 100.00,
            'unit_price' => 150.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $taxesData = [
            ['name' => 'VAT', 'percent' => 20],
            ['name' => 'GST', 'percent' => 10]
        ];

        $result = $this->item_taxes->save_value($taxesData, $itemData['item_id']);
        $this->assertTrue($result);

        $savedTaxes = $this->item_taxes->get_info($itemData['item_id']);

        $taxNames = array_column($savedTaxes, 'name');
        $this->assertContains('VAT', $taxNames);
        $this->assertContains('GST', $taxNames);
    }

    public function testImportMultipleItemsFromSimulatedCsv(): void
    {
        $csvData = [
            [
                'Id' => '',
                'Barcode' => 'ITEM-A',
                'Item Name' => 'First Item',
                'Category' => 'Category A',
                'Supplier ID' => '',
                'Cost Price' => '10.00',
                'Unit Price' => '20.00',
                'Tax 1 Name' => '',
                'Tax 1 Percent' => '',
                'Tax 2 Name' => '',
                'Tax 2 Percent' => '',
                'Reorder Level' => '5',
                'Description' => 'First item description',
                'Allow Alt Description' => '0',
                'Item has Serial Number' => '0',
                'Image' => '',
                'HSN' => '',
                'location_Warehouse' => '100'
            ],
            [
                'Id' => '',
                'Barcode' => 'ITEM-B',
                'Item Name' => 'Second Item',
                'Category' => 'Category B',
                'Supplier ID' => '',
                'Cost Price' => '15.00',
                'Unit Price' => '30.00',
                'Tax 1 Name' => '',
                'Tax 1 Percent' => '',
                'Tax 2 Name' => '',
                'Tax 2 Percent' => '',
                'Reorder Level' => '10',
                'Description' => 'Second item description',
                'Allow Alt Description' => '0',
                'Item has Serial Number' => '0',
                'Image' => '',
                'HSN' => '',
                'location_Warehouse' => '50'
            ]
        ];

        foreach ($csvData as $row) {
            $itemData = [
                'item_id' => (int)$row['Id'] ?: null,
                'name' => $row['Item Name'],
                'description' => $row['Description'],
                'category' => $row['Category'],
                'cost_price' => (float)$row['Cost Price'],
                'unit_price' => (float)$row['Unit Price'],
                'reorder_level' => (int)$row['Reorder Level'],
                'item_number' => $row['Barcode'] ?: null,
                'allow_alt_description' => empty($row['Allow Alt Description']) ? '0' : '1',
                'is_serialized' => empty($row['Item has Serial Number']) ? '0' : '1',
                'deleted' => false
            ];

            $this->assertTrue($this->item->save_value($itemData));
        }

        $item1 = $this->item->get_info_by_id_or_number('ITEM-A');
        $this->assertEquals('First Item', $item1->name);
        $this->assertSame(10.00, (float) $item1->cost_price);

        $item2 = $this->item->get_info_by_id_or_number('ITEM-B');
        $this->assertEquals('Second Item', $item2->name);
        $this->assertSame(15.00, (float) $item2->cost_price);
    }

    public function testImportUpdateExistingItem(): void
    {
        $originalData = [
            'item_id' => null,
            'item_number' => '1234567890',
            'name' => 'Original Name',
            'category' => 'Original Category',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($originalData));

        $updatedData = [
            'item_id' => $originalData['item_id'],
            'name' => 'Updated Name',
            'category' => 'Updated Category',
            'cost_price' => 15.00,
            'unit_price' => 30.00,
            'description' => 'New description',
            'reorder_level' => 10,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($updatedData, $updatedData['item_id']));

        $updatedItem = $this->item->getInfo($updatedData['item_id']);
        $this->assertEquals('Updated Name', $updatedItem->name);
        $this->assertEquals('Updated Category', $updatedItem->category);
        $this->assertSame(15.00, (float)$updatedItem->cost_price);
        $this->assertSame(30.00, (float)$updatedItem->unit_price);
    }

    public function testImportDeleteAttributeFromExistingItem(): void
    {
        $originalData = [
            'item_id' => null,
            'item_number' => '1234567890',
            'name' => 'Original Name',
            'category' => 'Original Category',
            'cost_price' => '10.00',
            'unit_price' => '20.00',
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($originalData));

        $definitionData = [
            'definition_name' => 'Color',
            'definition_type' => TEXT,
            'definition_flags' => 0,
            'deleted' => 0
        ];

        $this->assertTrue($this->attribute->saveDefinition($definitionData));

        //Assign attribute to item
        $attributeValue = 'Red';
        $attributeId = $this->attribute->saveAttributeValue(//need to properly assign an attribute link before this is going to work
            $attributeValue,
            $definitionData['definition_id'],
            $originalData['item_id'],
            false,
            TEXT
        );
        $this->assertGreaterThan(0, $attributeId, 'Attribute fixture must exist before testing _DELETE_');

        //Mock CSV import
        $updatedItemData = ['item_id' => $originalData['item_id']];
        $attributeDefinitionData = [$definitionData];
        $updatedValues = ['Color' => '_DELETE_'];

        $saveSuccess = $this->attribute->saveCSVRowAttributeData($updatedValues, $updatedItemData, $attributeDefinitionData);
        $this->assertTrue($saveSuccess);

        $resultingAttribute = $this->attribute->getAttributeValue($originalData['item_id'], $definitionData['definition_id']);
        $this->assertEquals(NEW_ENTRY, $resultingAttribute->attribute_id);
    }

    public function testImportItemWithAttributeText(): void
    {
        $itemData = [
            'item_id' => null,
            'item_number' => '1234567890',
            'name' => 'Item With Attribute',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $definitionData = [
            'definition_name' => 'Color',
            'definition_type' => TEXT,
            'definition_flags' => 0,
            'deleted' => 0
        ];

        $this->assertTrue($this->attribute->saveDefinition($definitionData));
        $this->assertNotEmpty($definitionData['definition_id']);
        $definitionId = $definitionData['definition_id'];

        $this->assertNotNull($definitionId);


        $attributeValue = 'Red';
        $attributeId = $this->attribute->saveAttributeValue(
            $attributeValue,
            $definitionId,
            $itemData['item_id'],
            false,
            TEXT
        );

        $this->assertNotFalse($attributeId);

        $savedValue = $this->attribute->getAttributeValue($itemData['item_id'], $definitionId);
        $this->assertEquals('Red', $savedValue->attribute_value);
    }

    public function testImportItemWithAttributeDropdown(): void
    {
        $itemData = [
            'item_id' => null,
            'item_number' => '1234567890',
            'name' => 'Item With Dropdown',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        // Mock Attribute DROPDOWN
        $definitionData = [
            'definition_name' => 'Size',
            'definition_type' => DROPDOWN,
            'definition_flags' => 0,
            'deleted' => 0
        ];
        $this->assertTrue($this->attribute->saveDefinition($definitionData));
        $definitionId = $definitionData['definition_id'];

        // Mock Attribute DROPDOWN Values
        $dropdownValues = ['Small', 'Medium', 'Large'];
        foreach ($dropdownValues as $value) {
            $this->attribute->saveAttributeValue(
                $value,
                $definitionId,
                false,
                false,
                DROPDOWN
            );
        }

        // Save dropdown attribute value for item
        $attributeValue = 'Medium';
        $attributeId = $this->attribute->saveAttributeValue(
            $attributeValue,
            $definitionId,
            $itemData['item_id'],
            false,
            DROPDOWN
        );

        $this->assertNotFalse($attributeId);

        $savedValue = $this->attribute->getAttributeValue($itemData['item_id'], $definitionId);
        $this->assertEquals('Medium', $savedValue->attribute_value);
    }

    public function testImportItemQuantityZero(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Item Zero Quantity',
            'category' => 'Test',
            'cost_price' => 5.00,
            'unit_price' => 10.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $locationId = 1;

        $itemQuantityData = [
            'item_id' => $itemData['item_id'],
            'location_id' => $locationId,
            'quantity' => 0
        ];

        $result = $this->item_quantity->save_value($itemQuantityData, $itemData['item_id'], $locationId);
        $this->assertTrue($result);

        $savedQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $locationId);
        $this->assertSame(0, (int)$savedQuantity->quantity);
    }

    public function testImportItemWithNegativeReorderLevel(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Item Negative Reorder',
            'category' => 'Test',
            'cost_price' => 5.00,
            'unit_price' => 10.00,
            'reorder_level' => -1,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $savedItem = $this->item->getInfo($itemData['item_id']);
        $this->assertSame(-1, (int)$savedItem->reorder_level);
    }

    public function testImportItemPriceRoundingBoundaries(): void
    {
        $cases = [
            [
                'cost_price' => 10.004,
                'unit_price' => 25.004,
                'expected_cost_price' => '10.00',
                'expected_unit_price' => '25.00',
            ],
            [
                'cost_price' => 10.005,
                'unit_price' => 25.005,
                'expected_cost_price' => '10.01',
                'expected_unit_price' => '25.01',
            ],
            [
                'cost_price' => 10.006,
                'unit_price' => 25.006,
                'expected_cost_price' => '10.01',
                'expected_unit_price' => '25.01',
            ],
        ];

        foreach ($cases as $case) {
            $itemData = [
                'item_id' => null,
                'name' => 'Rounding Boundary Item ' . $case['cost_price'],
                'category' => 'Test',
                'cost_price' => $case['cost_price'],
                'unit_price' => $case['unit_price'],
                'deleted' => 0
            ];

            $this->assertTrue($this->item->save_value($itemData));

            $savedItem = $this->item->getInfo($itemData['item_id']);

            $this->assertSame(
                $case['expected_cost_price'],
                number_format((float) $savedItem->cost_price, 2, '.', ''),
                'Cost price should be rounded correctly at the 3rd decimal boundary'
            );

            $this->assertSame(
                $case['expected_unit_price'],
                number_format((float) $savedItem->unit_price, 2, '.', ''),
                'Unit price should be rounded correctly at the 3rd decimal boundary'
            );
        }
    }

    public function testImportItemWithHsnCode(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Item With HSN',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'hsn_code' => '8471',
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $savedItem = $this->item->getInfo($itemData['item_id']);
        $this->assertEquals('8471', $savedItem->hsn_code);
    }

    public function testImportItemQuantityMultipleLocations(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Item Multi Location',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $locations = [
            'Warehouse' => 100,
            'Store' => 50,
            'Backroom' => 25,
        ];

        $locationIds = [];

        foreach ($locations as $locationName => $quantity) {
            $locationData = [
                'location_name' => $locationName,
                'deleted' => 0
            ];

            $this->assertTrue($this->stock_location->saveValue($locationData, NEW_ENTRY));
            $this->assertNotEmpty($locationData['location_id']);

            $locationIds[$locationName] = $locationData['location_id'];

            $result = $this->item_quantity->save_value(
                [
                    'item_id' => $itemData['item_id'],
                    'location_id' => $locationData['location_id'],
                    'quantity' => $quantity
                ],
                $itemData['item_id'],
                $locationData['location_id']
            );

            $this->assertTrue($result);
        }

        $warehouseQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $locationIds['Warehouse']);
        $this->assertSame(100, (int) $warehouseQuantity->quantity);

        $storeQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $locationIds['Store']);
        $this->assertSame(50, (int) $storeQuantity->quantity);

        $backroomQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $locationIds['Backroom']);
        $this->assertSame(25, (int) $backroomQuantity->quantity);
    }

    public function testCsvImportQuantityValidationNumeric(): void
    {
        $csvData = [
            'Id' => '',
            'Barcode' => 'VALID-ITEM',
            'Item Name' => 'Valid Item',
            'Category' => 'Test',
            'Cost Price' => '10.00',
            'Unit Price' => '20.00',
            'location_Warehouse' => '100'
        ];

        $this->assertIsNumeric($csvData['location_Warehouse']);
        $this->assertIsNumeric($csvData['Cost Price']);
        $this->assertIsNumeric($csvData['Unit Price']);
    }

    public function testCsvImportEmptyBarcodeAllowed(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Item Without Barcode',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_number' => null,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $this->assertIsInt($itemData['item_id']);
        $this->assertGreaterThan(0, $itemData['item_id']);

        $savedItem = $this->item->getInfo($itemData['item_id']);
        $this->assertEquals('Item Without Barcode', $savedItem->name);
    }

    public function testCsvImportItemExistsCheck(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Existing Item',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $exists = $this->item->exists((string) $itemData['item_id']);
        $this->assertTrue($exists);

        $notExists = $this->item->exists('999999');
        $this->assertFalse($notExists);
    }

    public function testFullCsvImportFlowSimulated(): void
    {
        $csvRow = [
            'Id' => '',
            'Barcode' => 'FULL-TEST-001',
            'Item Name' => 'Complete Test Item',
            'Category' => 'Electronics',
            'Supplier ID' => '',
            'Cost Price' => '50.00',
            'Unit Price' => '100.00',
            'Tax 1 Name' => 'VAT',
            'Tax 1 Percent' => '20',
            'Tax 2 Name' => '',
            'Tax 2 Percent' => '',
            'Reorder Level' => '10',
            'Description' => 'A complete test item for CSV import',
            'Allow Alt Description' => '1',
            'Item has Serial Number' => '0',
            'Image' => '',
            'HSN' => '84713020'
        ];

        $itemData = [
            'item_id' => (int)$csvRow['Id'] ?: null,
            'name' => $csvRow['Item Name'],
            'description' => $csvRow['Description'],
            'category' => $csvRow['Category'],
            'cost_price' => (float)$csvRow['Cost Price'],
            'unit_price' => (float)$csvRow['Unit Price'],
            'reorder_level' => (int)$csvRow['Reorder Level'],
            'item_number' => $csvRow['Barcode'] ?: null,
            'allow_alt_description' => empty($csvRow['Allow Alt Description']) ? '0' : '1',
            'is_serialized' => empty($csvRow['Item has Serial Number']) ? '0' : '1',
            'hsn_code' => $csvRow['HSN'],
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $taxesData = [];
        if (is_numeric($csvRow['Tax 1 Percent']) && $csvRow['Tax 1 Name'] !== '') {
            $taxesData[] = ['name' => $csvRow['Tax 1 Name'], 'percent' => $csvRow['Tax 1 Percent']];
        }
        if (is_numeric($csvRow['Tax 2 Percent']) && $csvRow['Tax 2 Name'] !== '') {
            $taxesData[] = ['name' => $csvRow['Tax 2 Name'], 'percent' => $csvRow['Tax 2 Percent']];
        }

        if (!empty($taxesData)) {
            $this->item_taxes->save_value($taxesData, $itemData['item_id']);
        }

        $locationId = 1;
        $quantity = 75;

        $quantityData = [
            'item_id' => $itemData['item_id'],
            'location_id' => $locationId,
            'quantity' => $quantity
        ];
        $this->item_quantity->save_value($quantityData, $itemData['item_id'], $locationId);

        $inventoryData = [
            'trans_inventory' => $quantity,
            'trans_items' => $itemData['item_id'],
            'trans_location' => $locationId,
            'trans_comment' => 'CSV import quantity',
            'trans_user' => 1
        ];
        $this->inventory->insert($inventoryData);

        $savedItem = $this->item->getInfo($itemData['item_id']);
        $this->assertEquals('Complete Test Item', $savedItem->name);
        $this->assertEquals('Electronics', $savedItem->category);
        $this->assertSame(50.00, (float)$savedItem->cost_price);
        $this->assertSame(100.00, (float)$savedItem->unit_price);
        $this->assertEquals('84713020', $savedItem->hsn_code);

        $savedQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $locationId);
        $this->assertSame($quantity, (int)$savedQuantity->quantity);

        $savedTaxes = $this->item_taxes->get_info($itemData['item_id']);
        $this->assertCount(1, $savedTaxes);
        $this->assertEquals('VAT', $savedTaxes[0]['name']);
        $this->assertEquals(20, (float)$savedTaxes[0]['percent']);

        $inventoryRecords = $this->inventory->get_inventory_data_for_item($itemData['item_id'], $locationId);
        $this->assertGreaterThanOrEqual(1, $inventoryRecords->getNumRows());
    }

    public function testImportCsvInvalidStockLocationColumn(): void
    {
        $csvRow = [
            'Id' => '',
            'Item Name' => 'Test Item Invalid Location',
            'Category' => 'Test',
            'Cost Price' => '10.00',
            'Unit Price' => '20.00',
            'location_NonExistentLocation' => '100'
        ];

        $allowedLocations = [1 => 'Warehouse'];

        $locationColumnsInCsv = [];
        foreach (array_keys($csvRow) as $key) {
            if (str_starts_with($key, 'location_')) {
                $locationColumnsInCsv[$key] = substr($key, 9);
            }
        }

        $invalidLocations = [];
        foreach ($locationColumnsInCsv as $column => $locationName) {
            if (!in_array($locationName, $allowedLocations)) {
                $invalidLocations[] = $locationName;
            }
        }

        $this->assertNotEmpty($invalidLocations, 'Should detect invalid location in CSV');
        $this->assertContains('NonExistentLocation', $invalidLocations);
    }

    public function testImportCsvValidStockLocationColumn(): void
    {
        $csvRow = [
            'Id' => '',
            'Item Name' => 'Test Item Valid Location',
            'Category' => 'Test',
            'Cost Price' => '10.00',
            'Unit Price' => '20.00',
            'location_Warehouse' => '100'
        ];

        $allowedLocations = [1 => 'Warehouse'];

        $locationColumnsInCsv = [];
        foreach (array_keys($csvRow) as $key) {
            if (str_starts_with($key, 'location_')) {
                $locationColumnsInCsv[$key] = substr($key, 9);
            }
        }

        $invalidLocations = [];
        foreach ($locationColumnsInCsv as $column => $locationName) {
            if (!in_array($locationName, $allowedLocations)) {
                $invalidLocations[] = $locationName;
            }
        }

        $this->assertEmpty($invalidLocations, 'Should have no invalid locations');
    }

    public function testImportCsvMixedValidAndInvalidLocations(): void
    {
        $csvRow = [
            'Id' => '',
            'Item Name' => 'Test Item Mixed Locations',
            'Category' => 'Test',
            'Cost Price' => '10.00',
            'Unit Price' => '20.00',
            'location_Warehouse' => '100',
            'location_InvalidLocation' => '50'
        ];

        $allowedLocations = [1 => 'Warehouse', 2 => 'Store'];

        $locationColumnsInCsv = [];
        foreach (array_keys($csvRow) as $key) {
            if (str_starts_with($key, 'location_')) {
                $locationColumnsInCsv[$key] = substr($key, 9);
            }
        }

        $invalidLocations = [];
        foreach ($locationColumnsInCsv as $column => $locationName) {
            if (!in_array($locationName, $allowedLocations)) {
                $invalidLocations[] = $locationName;
            }
        }

        $this->assertCount(1, $invalidLocations, 'Should have exactly one invalid location');
        $this->assertContains('InvalidLocation', $invalidLocations);
    }

    public function testValidateCsvStockLocations(): void
    {
        $csvContent = "Id,\"Item Name\",Category,\"Cost Price\",\"Unit Price\",\"location_Warehouse\",\"location_FakeLocation\"\n";
        $csvContent .= ",Test Item,Test,10.00,20.00,100,50\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_location_test_');
        file_put_contents($tempFile, $csvContent);

        $rows = getCsvFile($tempFile);
        $this->assertCount(1, $rows);

        $row = $rows[0];
        $this->assertArrayHasKey('location_Warehouse', $row);
        $this->assertArrayHasKey('location_FakeLocation', $row);

        unlink($tempFile);
    }

    public function testImportItemQuantityOnlyForValidLocations(): void
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Item Location Test',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0
        ];

        $this->assertTrue($this->item->save_value($itemData));

        $uniqueId = uniqid();
        $locations = ['Warehouse' . $uniqueId, 'Store' . $uniqueId];

        $allowedLocations = [];
        foreach ($locations as $locationName) {
            $currentLocation = ['location_name' => $locationName, 'deleted' => 0];
            $this->assertTrue($this->stock_location->saveValue($currentLocation, NEW_ENTRY));
            $allowedLocations[$currentLocation['location_id']] = $locationName;
        }

        $csvRowSimulated = [
            'location_Warehouse' . $uniqueId => '100',
            'location_Store' . $uniqueId => '50',
            'location_NonExistent' => '25'
        ];

        foreach ($allowedLocations as $locationId => $locationName) {
            $columnName = "location_$locationName";
            if (isset($csvRowSimulated[$columnName]) || $csvRowSimulated[$columnName] === '0') {
                $quantityData = [
                    'item_id' => $itemData['item_id'],
                    'location_id' => $locationId,
                    'quantity' => (int)$csvRowSimulated[$columnName]
                ];
                $this->item_quantity->save_value($quantityData, $itemData['item_id'], $locationId);
            }
        }

        $warehouseId = array_search('Warehouse' . $uniqueId, $allowedLocations, true);
        $warehouseQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $warehouseId);
        $this->assertSame(100, (int)$warehouseQuantity->quantity);

        $storeId = array_search('Store'. $uniqueId, $allowedLocations, true);
        $storeQuantity = $this->item_quantity->get_item_quantity($itemData['item_id'], $storeId);
        $this->assertSame(50, (int)$storeQuantity->quantity);

        $result = $this->item_quantity->exists($itemData['item_id'], 999);
        $this->assertFalse($result, 'Should not have quantity for non-existent location');
    }

    public function testDetectCsvLocationColumns(): void
    {
        $row = [
            'Id' => '',
            'Item Name' => 'Test',
            'location_Warehouse' => '100',
            'location_Store' => '50',
            'attribute_Color' => 'Red'
        ];

        $locationColumns = [];
        foreach (array_keys($row) as $key) {
            if (str_starts_with($key, 'location_')) {
                $locationColumns[$key] = substr($key, 9);
            }
        }

        $this->assertCount(2, $locationColumns);
        $this->assertArrayHasKey('location_Warehouse', $locationColumns);
        $this->assertArrayHasKey('location_Store', $locationColumns);
        $this->assertEquals('Warehouse', $locationColumns['location_Warehouse']);
        $this->assertEquals('Store', $locationColumns['location_Store']);
    }

    public function testValidateLocationNamesCaseSensitivity(): void
    {
        $allowedLocations = [1 => 'Warehouse', 2 => 'Store'];

        $csvLocationName = 'warehouse';

        $isValid = in_array($csvLocationName, $allowedLocations);
        $this->assertFalse($isValid, 'Location names should be case-sensitive');

        $csvLocationName = 'Warehouse';
        $isValid = in_array($csvLocationName, $allowedLocations);
        $this->assertTrue($isValid, 'Valid location name should pass validation');
    }

    private function seedExportableItem(string $itemName): array
    {
        $itemData = [
            'item_id'    => null,
            'name'       => $itemName,
            'category'   => 'Test Category',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted'    => 0
        ];
        $this->assertTrue($this->item->save_value($itemData));

        $locationId = 1;
        $quantityData = [
            'item_id'     => $itemData['item_id'],
            'location_id' => $locationId,
            'quantity'    => 10
        ];
        $this->item_quantity->save_value($quantityData, $itemData['item_id'], $locationId);

        $inventoryData = [
            'trans_inventory' => 10,
            'trans_items'     => $itemData['item_id'],
            'trans_location'  => $locationId,
            'trans_comment'   => 'Export test seed',
            'trans_user'      => 1
        ];
        $this->inventory->insert($inventoryData);

        return $itemData;
    }

    public function testGetExportAll_StreamsCsvDownload(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $itemData = $this->seedExportableItem('Export All Csv Item ' . uniqid());

        $response = $this->get('/items/exportAll/csv?search=');

        $response->assertStatus(200);
        $body = $this->downloadResponseBody($response->response());

        $contentDisposition = $response->response()->getHeaderLine('Content-Disposition');
        $this->assertStringContainsString('attachment', $contentDisposition);
        $this->assertStringContainsString('items_', $contentDisposition);
        $this->assertStringContainsString($itemData['name'], $body);
    }

    public function testGetExportAll_StreamsPdfDownload(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $this->seedExportableItem('Export All Pdf Item ' . uniqid());

        $response = $this->get('/items/exportAll/pdf?search=');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->response()->getHeaderLine('Content-Type'));

        $body = (string) $response->response()->getBody();
        $this->assertNotEmpty($body);
        $this->assertStringStartsWith('%PDF-', $body);
    }

    public function testGetExportAll_FiltersResultsBySearchTerm(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);

        $matchingName = 'Zebra Widget ' . uniqid();
        $otherName = 'Gadget Thing ' . uniqid();

        $this->seedExportableItem($matchingName);
        $this->seedExportableItem($otherName);

        $response = $this->get('/items/exportAll/csv?search=' . urlencode('Zebra'));

        $response->assertStatus(200);
        $body = $this->downloadResponseBody($response->response());
        $this->assertStringContainsString($matchingName, $body);
        $this->assertStringNotContainsString($otherName, $body);
    }

    public function testGetSearch_RejectsUnauthorizedStockLocation(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "AuthWh_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "UnauthWh_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $response = $this->get("/items/search?search=&limit=10&offset=0&sort=items.name&order=asc&stock_location={$locBId}");

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testGetSearch_AcceptsAuthorizedStockLocation(): void
    {
        $suffix = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "AllowedWh_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $response = $this->get("/items/search?search=&limit=10&offset=0&sort=items.name&order=asc&stock_location={$locAId}");

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertArrayHasKey('total', $result);
        $this->assertArrayHasKey('rows', $result);
    }

    public function testGetSearch_AcceptsOmittedLocationWhenFallbackDefaultExists(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "FallbackWhA_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "FallbackWhB_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $allowedItemData = [
            'item_id' => null,
            'name' => "OmittedFallbackAllowed_{$suffixA}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_type' => (string) ITEM,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($allowedItemData));
        $allowedItemId = (int) $allowedItemData['item_id'];

        $deniedItemData = [
            'item_id' => null,
            'name' => "OmittedFallbackDenied_{$suffixB}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_type' => (string) ITEM,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($deniedItemData));
        $deniedItemId = (int) $deniedItemData['item_id'];

        $this->item_quantity->save_value(['item_id' => $allowedItemId, 'location_id' => $locAId, 'quantity' => 10], $allowedItemId, $locAId);
        $this->item_quantity->save_value(['item_id' => $deniedItemId, 'location_id' => $locBId, 'quantity' => 10], $deniedItemId, $locBId);

        $this->inventory->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_inventory' => 10,
            'trans_items'     => $allowedItemId,
            'trans_location'  => $locAId,
            'trans_comment'   => 'Omitted fallback allowed setup',
            'trans_user'      => $personId,
        ]);

        $this->inventory->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_inventory' => 10,
            'trans_items'     => $deniedItemId,
            'trans_location'  => $locBId,
            'trans_comment'   => 'Omitted fallback denied setup',
            'trans_user'      => $personId,
        ]);

        $response = $this->get('/items/search?search=OmittedFallback&limit=10&offset=0&sort=items.name&order=asc');

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);

        $names = array_column($result['rows'], 'name');
        $this->assertContains("OmittedFallbackAllowed_{$suffixA}", $names);
        $this->assertNotContains("OmittedFallbackDenied_{$suffixB}", $names);
    }

    public function testGetSearch_RejectsFilterOverridesOfAuthorizedStockLocation(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "FilterOverrideAllowed_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "FilterOverrideDenied_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $allowedItemData = [
            'item_id' => null,
            'name' => "FilterOverrideAllowed_{$suffixA}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_type' => (string) ITEM,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($allowedItemData));
        $allowedItemId = (int) $allowedItemData['item_id'];

        $deniedItemData = [
            'item_id' => null,
            'name' => "FilterOverrideDenied_{$suffixB}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_type' => (string) ITEM,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($deniedItemData));
        $deniedItemId = (int) $deniedItemData['item_id'];

        $this->item_quantity->save_value(['item_id' => $allowedItemId, 'location_id' => $locAId, 'quantity' => 10], $allowedItemId, $locAId);
        $this->item_quantity->save_value(['item_id' => $deniedItemId, 'location_id' => $locBId, 'quantity' => 99], $deniedItemId, $locBId);

        $this->inventory->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_inventory' => 10,
            'trans_items'     => $allowedItemId,
            'trans_location'  => $locAId,
            'trans_comment'   => 'Filter override allowed setup',
            'trans_user'      => $personId,
        ]);

        $this->inventory->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_inventory' => 99,
            'trans_items'     => $deniedItemId,
            'trans_location'  => $locBId,
            'trans_comment'   => 'Filter override denied setup',
            'trans_user'      => $personId,
        ]);

        $response = $this->get('/items/search?search=FilterOverride&limit=10&offset=0&sort=quantity&order=asc&stock_location=' . $locAId . '&filters%5B%5D=stock_location_id');

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);

        $names = array_column($result['rows'], 'name');
        $this->assertContains("FilterOverrideAllowed_{$suffixA}", $names);
        $this->assertNotContains("FilterOverrideDenied_{$suffixB}", $names);
    }

    public function testGetSearch_RejectsOmittedLocationWhenNoUsableDefault(): void
    {
        $suffix = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "NoDefaultLoc_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $db = Config::connect($this->DBGroup);
        $db->table('stock_locations')->where('location_id', $locAId)->update(['deleted' => 1, 'sort_order' => null]);

        $response = $this->get('/items/search?search=&limit=10&offset=0&sort=items.name&order=asc');

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('rows', $result);
    }

    public function testGetSearch_RejectsArrayStockLocation(): void
    {
        $suffix = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "ArrayLoc_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $response = $this->get("/items/search?search=&limit=10&offset=0&sort=items.name&order=asc&stock_location%5B%5D={$locAId}&stock_location%5B%5D=999");

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('rows', $result);
    }

    public function testGetSearch_RejectsDeletedStockLocation(): void
    {
        $suffix = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "DeletedLoc_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $db = Config::connect($this->DBGroup);
        $db->table('stock_locations')->where('location_id', $locAId)->update(['deleted' => 1, 'sort_order' => null]);

        $response = $this->get("/items/search?search=&limit=10&offset=0&sort=items.name&order=asc&stock_location={$locAId}");

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('rows', $result);
    }

    public function testGetCountDetails_ExcludesUnauthorizedLocations(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "AuthWh2_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "UnauthWh2_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemData = [
            'item_id' => null,
            'name' => "CountDetailsItem_{$suffixA}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($itemData));
        $itemId = (int) $itemData['item_id'];

        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locAId, 'quantity' => 10], $itemId, $locAId);
        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locBId, 'quantity' => 99], $itemId, $locBId);

        $response = $this->get("/items/countDetails/{$itemId}");
        $response->assertStatus(200);

        $html = $response->getBody();
        $this->assertStringNotContainsString($locationB['location_name'], $html);
        $this->assertStringContainsString($locationA['location_name'], $html);
    }

    public function testGetCountDetails_RendersWhenNoAllowedLocations(): void
    {
        $suffix = bin2hex(random_bytes(8));

        $personId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($personId);

        $itemData = [
            'item_id' => null,
            'name' => "NoLocationsItem_{$suffix}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_type' => (string) ITEM,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($itemData));
        $itemId = (int) $itemData['item_id'];

        $response = $this->get("/items/countDetails/{$itemId}");

        $response->assertStatus(200);
        $this->assertStringContainsString($itemData['name'], (string) $response->getBody());
    }

    public function testGetCountDetails_ExcludesDeniedLocationInventoryHistory(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "HistAllowed_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "HistDenied_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemData = [
            'item_id' => null,
            'name' => "HistItem_{$suffixA}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_type' => (string) ITEM,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($itemData));
        $itemId = (int) $itemData['item_id'];

        $this->inventory->insert([
            'trans_date' => date('Y-m-d H:i:s'),
            'trans_inventory' => 5,
            'trans_items' => $itemId,
            'trans_location' => $locAId,
            'trans_comment' => 'ALLOWED-HIST-' . $suffixA,
            'trans_user' => $personId,
        ]);

        $this->inventory->insert([
            'trans_date' => date('Y-m-d H:i:s'),
            'trans_inventory' => 7,
            'trans_items' => $itemId,
            'trans_location' => $locBId,
            'trans_comment' => 'DENIED-HIST-' . $suffixB,
            'trans_user' => $personId,
        ]);

        $response = $this->get("/items/countDetails/{$itemId}");
        $response->assertStatus(200);

        $html = (string) $response->getBody();
        $this->assertStringContainsString('ALLOWED-HIST-' . $suffixA, $html);
        $this->assertStringNotContainsString('DENIED-HIST-' . $suffixB, $html);
    }

    public function testGetCountDetails_ExposesOnlyAllowedQuantity(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "QtyAllowed_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "QtyDenied_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemData = [
            'item_id' => null,
            'name' => "QtyItem_{$suffixA}",
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'item_type' => (string) ITEM,
            'deleted' => 0,
        ];
        $this->assertTrue($this->item->save_value($itemData));
        $itemId = (int) $itemData['item_id'];

        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locAId, 'quantity' => 424242], $itemId, $locAId);
        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locBId, 'quantity' => 987654], $itemId, $locBId);

        $response = $this->get("/items/countDetails/{$itemId}");
        $response->assertStatus(200);

        $html = (string) $response->getBody();
        $this->assertStringContainsString('424242', $html);
        $this->assertStringNotContainsString('987654', $html);
    }

    public function testPostSaveInventory_RejectsUnauthorizedStockLocation(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "AuthWarehouse_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "UnauthWarehouse_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $permA = 'items_' . $locationA['location_name'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => $permA, 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemId = $this->createTestItem();

        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locAId, 'quantity' => 10], $itemId, $locAId);
        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locBId, 'quantity' => 5], $itemId, $locBId);

        $response = $this->post("/items/saveInventory/{$itemId}", [
            'stock_location' => $locBId,
            'newquantity'    => 3,
            'trans_comment'  => 'unauthorized_test',
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $qtyB = $this->item_quantity->get_item_quantity($itemId, $locBId);
        $this->assertSame(5, (int) $qtyB->quantity);
    }

    public function testPostSaveInventory_AcceptsAuthorizedStockLocation(): void
    {
        $suffix = bin2hex(random_bytes(8));
        $locationA = ['location_name' => "AllowedWh_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));
        $locAId = (int) $locationA['location_id'];

        $permA = 'items_' . $locationA['location_name'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => $permA, 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemId = $this->createTestItem();

        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locAId, 'quantity' => 10], $itemId, $locAId);

        $response = $this->post("/items/saveInventory/{$itemId}", [
            'stock_location' => $locAId,
            'newquantity'    => 5,
            'trans_comment'  => 'authorized_test',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $qtyA = $this->item_quantity->get_item_quantity($itemId, $locAId);
        $this->assertSame(15, (int) $qtyA->quantity);
    }

    public function testPostSaveInventory_RejectsNonIntegerStockLocation(): void
    {
        $suffix = bin2hex(random_bytes(8));
        $locationA = ['location_name' => "Wh{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));
        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemId = $this->createTestItem();

        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locAId, 'quantity' => 10], $itemId, $locAId);

        $response = $this->post("/items/saveInventory/{$itemId}", [
            'stock_location' => $locAId . '.9',
            'newquantity'    => 3,
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $qtyA = $this->item_quantity->get_item_quantity($itemId, $locAId);
        $this->assertSame(10, (int) $qtyA->quantity);
    }

    public function testPostSave_AcceptsOmittedStockLocationQuantity(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "KeepA_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "KeepB_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationB['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemData = $this->baseItemPostData();
        $itemData['quantity_' . $locAId] = '1';

        $response = $this->post('/items/save', $itemData);
        $response->assertStatus(200);
        $itemResult = json_decode($response->getJSON(), true);
        $this->assertTrue($itemResult['success']);
        $itemId = (int) $itemResult['id'];

        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locBId, 'quantity' => 10], $itemId, $locBId);

        $updateData = $this->baseItemPostData();
        $updateData['quantity_' . $locAId] = '2';

        $response = $this->post("/items/save/{$itemId}", $updateData);
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $qtyA = $this->item_quantity->get_item_quantity($itemId, $locAId);
        $qtyB = $this->item_quantity->get_item_quantity($itemId, $locBId);
        $this->assertSame(2, (int) $qtyA->quantity);
        $this->assertSame(10, (int) $qtyB->quantity);
    }

    public function testPostSave_RejectsMalformedStockLocationQuantity(): void
    {
        $suffix = bin2hex(random_bytes(8));
        $locationA = ['location_name' => "InvalidQty_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));
        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemData = $this->baseItemPostData();
        $itemData['quantity_' . $locAId] = '5';

        $response = $this->post('/items/save', $itemData);
        $response->assertStatus(200);
        $itemResult = json_decode($response->getJSON(), true);
        $this->assertTrue($itemResult['success']);
        $itemId = (int) $itemResult['id'];

        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locAId, 'quantity' => 10], $itemId, $locAId);

        $updateData = $this->baseItemPostData();
        $updateData['quantity_' . $locAId] = 'not-a-number';

        $response = $this->post("/items/save/{$itemId}", $updateData);
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $qtyA = $this->item_quantity->get_item_quantity($itemId, $locAId);
        $this->assertSame(10, (int) $qtyA->quantity);
    }

    public function testPostSaveInventory_RejectsInvalidStockLocation(): void
    {
        $suffix = bin2hex(random_bytes(8));
        $locationA = ['location_name' => "Guard{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));
        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'items', 'menu_group' => 'home'],
                ['permission_id' => 'items_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsItemsEmployee($personId);

        $itemId = $this->createTestItem();
        $this->item_quantity->save_value(['item_id' => $itemId, 'location_id' => $locAId, 'quantity' => 10], $itemId, $locAId);

        $invalidLocations = [0, -1, 999999999, ['1', '2']];
        foreach ($invalidLocations as $stockLocation) {
            $response = $this->post("/items/saveInventory/{$itemId}", [
                'stock_location' => $stockLocation,
                'newquantity'    => 3,
            ]);

            $response->assertStatus(403);
            $result = json_decode($response->getJSON(), true);
            $this->assertFalse($result['success']);
            $this->assertSame(10, (int) $this->item_quantity->get_item_quantity($itemId, $locAId)->quantity);
        }

        $response = $this->post("/items/saveInventory/{$itemId}", ['newquantity' => 3]);
        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(10, (int) $this->item_quantity->get_item_quantity($itemId, $locAId)->quantity);
    }

    public function testPostRemoveLogo_RejectsGet(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $itemId = $this->createItemWithLogo('existing-image.png');

        $this->expectException(PageNotFoundException::class);

        try {
            $this->get("/items/removeLogo/{$itemId}");
        } finally {
            $this->assertSame('existing-image.png', $this->item->getInfo($itemId)->pic_filename);
        }
    }

    public function testPostRemoveLogo_ClearsOnlyTheRequestedImage(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $itemId = $this->createItemWithLogo('remove-me.png');
        $otherItemId = $this->createItemWithLogo('keep-me.png');

        $response = $this->post("/items/removeLogo/{$itemId}");
        $response->assertStatus(200);
        $this->assertSame(['success' => true], json_decode($response->getJSON(), true));
        $this->assertNull($this->item->getInfo($itemId)->pic_filename);
        $this->assertSame('keep-me.png', $this->item->getInfo($otherItemId)->pic_filename);
    }

    public function testPostRemoveLogo_RequiresItemsGrant(): void
    {
        $this->loginAsItemsEmployee($this->createEmployee());
        $itemId = $this->createItemWithLogo('protected-image.png');

        $response = $this->post("/items/removeLogo/{$itemId}");

        $response->assertRedirectTo(site_url('no_access/items/'));
        $this->assertSame('protected-image.png', $this->item->getInfo($itemId)->pic_filename);
    }

    public function testPostRemoveLogo_ReportsFailedSave(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $itemId = $this->createItemWithLogo('unsaved-image.png');
        $item = $this->createMock(Item::class);
        $item->expects($this->once())
            ->method('save_value')
            ->with(['pic_filename' => null], $itemId)
            ->willReturn(false);
        Factories::injectMock('models', Item::class, $item);

        $response = $this->post("/items/removeLogo/{$itemId}");
        $response->assertStatus(200);
        $this->assertSame(['success' => false], json_decode($response->getJSON(), true));
    }

    public function testGetView_ConfiguresImageRemovalAsPost(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $itemId = $this->createItemWithLogo('shown-image.png');

        $response = $this->get("/items/view/{$itemId}");
        $response->assertStatus(200);
        $this->assertMatchesRegularExpression(
            "~\\b(?:type|method)\\s*:\\s*['\"]POST['\"][^{}]*\\burl\\s*:\\s*['\"]items/removeLogo/{$itemId}['\"]~i",
            $response->getBody()
        );
    }

    private function createItemWithLogo(string $filename): int
    {
        $itemId = $this->createTestItem();
        $itemData = ['pic_filename' => $filename];
        $this->assertTrue($this->item->save_value($itemData, $itemId));
        $this->assertSame($filename, $this->item->getInfo($itemId)->pic_filename);

        return $itemId;
    }

    public function testPostSave_ReportsAnItemCreatedByTheFormAsNewInTheItemSavedContext(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $captured = [];
        $listener = static function (array $itemIds, array $pluginData = [], array $context = []) use (&$captured): void {
            $captured[] = ['ids' => $itemIds, 'context' => $context];
        };
        Events::on('item_saved', $listener);

        try {
            $result = json_decode($this->post('/items/save', $this->baseItemPostData())->getJSON(), true);
        } finally {
            Events::removeListener('item_saved', $listener);
        }

        $this->assertTrue($result['success']);
        $itemId = (int) $result['id'];
        $this->assertCount(1, $captured);
        $this->assertSame([$itemId], $captured[0]['ids']);
        $this->assertSame(['source' => 'form', 'new_item_ids' => [$itemId]], $captured[0]['context']);
    }

    public function testPostSave_ReportsNoNewItemIdsWhenAnExistingItemIsUpdated(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $itemId = (int) json_decode($this->post('/items/save', $this->baseItemPostData())->getJSON(), true)['id'];
        $captured = [];
        $listener = static function (array $itemIds, array $pluginData = [], array $context = []) use (&$captured): void {
            $captured[] = $context;
        };
        Events::on('item_saved', $listener);

        try {
            $this->post("/items/save/{$itemId}", $this->baseItemPostData())->assertStatus(200);
        } finally {
            Events::removeListener('item_saved', $listener);
        }

        $this->assertSame([['source' => 'form', 'new_item_ids' => []]], $captured);
    }

    public function testPostSave_StillWorksForListenersThatOnlyAcceptTheItemIds(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $seen = [];
        $listener = static function (array $itemIds) use (&$seen): void {
            $seen[] = $itemIds;
        };
        Events::on('item_saved', $listener);

        try {
            $result = json_decode($this->post('/items/save', $this->baseItemPostData())->getJSON(), true);
        } finally {
            Events::removeListener('item_saved', $listener);
        }

        $this->assertSame([[(int) $result['id']]], $seen);
    }

    public function testPostImportCsvFile_ReportsOnlyTheCreatedRowsAsNewItemIds(): void
    {
        $employeeId = $this->createItemsEmployee();
        $this->loginAsItemsEmployee($employeeId);
        session()->set('person_id', $employeeId);
        $existingId = $this->createTestItem();

        $allowedLocations  = $this->stock_location->get_allowed_locations();
        $attributeDefNames = $this->attribute->getDefinitionNames();
        unset($attributeDefNames[NEW_ENTRY]);
        $headerLine = trim(substr(generateImportItemsCsv($allowedLocations, $attributeDefNames), 3));
        $headers    = str_getcsv($headerLine);
        $buildRow   = static function (array $overrides) use ($headers): string {
            $stream = fopen('php://temp', 'r+');
            fputcsv($stream, array_map(static fn (string $header): string => $overrides[$header] ?? '', $headers));
            rewind($stream);
            $line = (string) stream_get_contents($stream);
            fclose($stream);

            return $line;
        };
        $newName = 'CsvNew_' . uniqid();
        $csv     = $headerLine . "\n"
            . $buildRow(['Id' => (string) $existingId, 'Barcode' => 'BC-UPD-' . uniqid(), 'Item Name' => 'CsvUpdated_' . uniqid(), 'Category' => 'Cat', 'Cost Price' => '5.00', 'Unit Price' => '10.00', 'Reorder Level' => '1'])
            . $buildRow(['Barcode' => 'BC-NEW-' . uniqid(), 'Item Name' => $newName, 'Category' => 'Cat', 'Cost Price' => '5.00', 'Unit Price' => '10.00', 'Reorder Level' => '1']);

        $tempFile = tempnam(sys_get_temp_dir(), 'items_csv_import_');
        file_put_contents($tempFile, $csv);
        $_FILES['file_path'] = ['name' => 'items.csv', 'type' => 'text/csv', 'tmp_name' => $tempFile, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tempFile)];

        $captured = [];
        $listener = static function (array $itemIds, array $pluginData = [], array $context = []) use (&$captured): void {
            $captured[] = ['ids' => $itemIds, 'context' => $context];
        };
        Events::on('item_saved', $listener);

        try {
            $body = json_decode($this->post('/items/importCsvFile')->getJSON(), true);
        } finally {
            Events::removeListener('item_saved', $listener);
            unset($_FILES['file_path']);
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
        }

        $this->assertTrue($body['success'], $body['message'] ?? '');
        $newId = (int) Database::connect()->table('items')->where('name', $newName)->get()->getRow()->item_id;
        $this->assertCount(1, $captured);
        $this->assertEqualsCanonicalizing([$existingId, $newId], array_map('intval', $captured[0]['ids']));
        $this->assertSame('csv_import', $captured[0]['context']['source']);
        $this->assertSame([$newId], array_map('intval', $captured[0]['context']['new_item_ids']));
    }

    public function testGetCsvImport_RendersContentOfTheCsvImportFormHook(): void
    {
        $this->loginAsItemsEmployee($this->createItemsEmployee());
        $listener = static function (): void {
            echo '<span id="csv-hook-marker">hooked</span>';
        };
        Events::on('view:item_csv_import_form_fields', $listener);

        try {
            $html = $this->get('/items/csvImport')->getBody();
        } finally {
            Events::removeListener('view:item_csv_import_form_fields', $listener);
        }

        $this->assertStringContainsString('id="csv-hook-marker"', $html);
        $this->assertStringContainsString('id="csv_form"', $html);
    }
}
