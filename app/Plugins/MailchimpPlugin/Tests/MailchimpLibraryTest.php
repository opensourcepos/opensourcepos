<?php

declare(strict_types=1);

namespace App\Plugins\MailchimpPlugin\Tests;

use App\Plugins\MailchimpPlugin\Libraries\MailchimpLibrary;
use CodeIgniter\Test\CIUnitTestCase;
use stdClass;

class MailchimpLibraryTest extends CIUnitTestCase
{
    private function unconfigured(): MailchimpLibrary
    {
        return new MailchimpLibrary(['api_key' => '', 'list_id' => '']);
    }

    private function customer(string $email): stdClass
    {
        $customer        = new stdClass();
        $customer->email = $email;

        return $customer;
    }

    public function testGetLists_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->getLists());
    }

    public function testGetList_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->getList('abc'));
    }

    public function testGetMembers_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->getMembers('abc', 10, 0));
    }

    public function testGetMemberInfo_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->getMemberInfo('abc', 'a@example.com'));
    }

    public function testGetMemberActivity_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->getMemberActivity('abc', 'a@example.com'));
    }

    public function testAddMember_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->addMember('abc', 'a@example.com', 'Ann', 'Lee'));
    }

    public function testUpdateMember_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->updateMember('abc', 'a@example.com', 'Ann', 'Lee'));
    }

    public function testAddOrUpdateMember_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->addOrUpdateMember('abc', 'a@example.com', 'Ann', 'Lee', 'subscribed'));
    }

    public function testRemoveMember_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->removeMember('abc', 'a@example.com'));
    }

    public function testDeleteSubscription_ReturnsFalseWithoutApiKey(): void
    {
        $this->assertFalse($this->unconfigured()->deleteSubscription($this->customer('a@example.com')));
    }

    public function testSynchronizeSubscription_ReturnsFalseWithoutApiKeyOrList(): void
    {
        $result = $this->unconfigured()->synchronizeSubscription(['email' => 'a@example.com'], ['person_id' => 1], 'subscribed');

        $this->assertFalse($result);
    }

    public function testSynchronizeSubscription_ReturnsFalseWithoutListId(): void
    {
        $library = new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => '']);

        $this->assertFalse($library->synchronizeSubscription(['email' => 'a@example.com'], ['person_id' => 1], 'subscribed'));
    }

    public function testSynchronizeSubscription_ReturnsFalseWhenCustomerHasNoEmail(): void
    {
        $library = new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => 'list1']);

        $this->assertFalse($library->synchronizeSubscription(['email' => ''], ['person_id' => 1], 'subscribed'));
    }

    public function testGetMailchimpViewData_ReturnsEmptyArrayWhenCustomerHasNoEmail(): void
    {
        $library = new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => 'list1']);

        $this->assertSame([], $library->getMailchimpViewData($this->customer('')));
    }

    public function testGetMailchimpViewData_ReturnsEmptyArrayWithoutApiKey(): void
    {
        $this->assertSame([], $this->unconfigured()->getMailchimpViewData($this->customer('a@example.com')));
    }

    public function testDeleteSubscription_ReturnsFalseWithoutListId(): void
    {
        $library = new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => '']);

        $this->assertFalse($library->deleteSubscription($this->customer('a@example.com')));
    }

    public function testDeleteSubscription_ReturnsFalseWithoutEmail(): void
    {
        $library = new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => 'list1']);

        $this->assertFalse($library->deleteSubscription($this->customer('')));
    }

    public function testIsConfigured_RequiresApiKeyAndListId(): void
    {
        $this->assertTrue((new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => 'list1']))->isConfigured());
        $this->assertFalse((new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => '']))->isConfigured());
        $this->assertFalse($this->unconfigured()->isConfigured());
    }

    public function testHasUsableApiKey_RejectsKeyWithInvalidDatacenter(): void
    {
        $this->assertTrue((new MailchimpLibrary(['api_key' => 'key-us1']))->hasUsableApiKey());
        $this->assertFalse((new MailchimpLibrary(['api_key' => 'key-evil.com']))->hasUsableApiKey());
    }

    public function testGetMailchimpViewData_ReturnsEmptyArrayWithoutListId(): void
    {
        $library = new MailchimpLibrary(['api_key' => 'key-us1', 'list_id' => '']);

        $this->assertSame([], $library->getMailchimpViewData($this->customer('a@example.com')));
    }

    public function testSynchronizeSubscription_SendsConfiguredListIdAndEmail(): void
    {
        $library = new class (['api_key' => 'key-us1', 'list_id' => 'list42']) extends MailchimpLibrary {
            public array $captured = [];

            public function addOrUpdateMember(string $listId, string $email, string $firstName, string $lastName, string $status, array $parameters = []): bool|array
            {
                $this->captured = [$listId, $email, $status];

                return true;
            }
        };

        $synced = $library->synchronizeSubscription(
            ['email' => 'a@example.com', 'first_name' => 'Ann', 'last_name' => 'Lee'],
            ['person_id' => 7],
            'subscribed'
        );

        $this->assertTrue($synced);
        $this->assertSame(['list42', 'a@example.com', 'subscribed'], $library->captured);
    }
}
