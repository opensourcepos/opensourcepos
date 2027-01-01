<?php

namespace Tests\Support;

use CodeIgniter\BaseModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use ReflectionProperty;

trait FailedQueryConnectionTrait
{
    protected function failingConnection(): BaseConnection
    {
        $realConnection = Database::connect($this->DBGroup);
        $driverClass     = $realConnection::class;
        $builderClass    = str_replace('Connection', 'Builder', $driverClass);

        $db = $this->getMockBuilder($driverClass)
            ->disableOriginalConstructor()
            ->onlyMethods(['query', 'error', 'table'])
            ->getMock();
        $db->method('query')->willReturn(false);
        $db->method('error')->willReturn(['code' => 1, 'message' => 'simulated query failure']);
        $db->method('table')->willReturnCallback(static fn (string $tableName): object => new $builderClass($tableName, $db));

        return $db;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function modelWithFailingQuery(string $class): object
    {
        $model = new $class();

        $prop = new ReflectionProperty(BaseModel::class, 'db');
        $prop->setValue($model, $this->failingConnection());

        return $model;
    }
}
