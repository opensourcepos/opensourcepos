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
}
