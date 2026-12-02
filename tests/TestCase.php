<?php

namespace Tests;

use Database\Seeders\DocumentTypeSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkingDaySettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Every test database starts with the roles, the document types and
     * the working days, as a real install does.
     */
    protected function setUpTraits()
    {
        $uses = parent::setUpTraits();

        if (isset($uses[RefreshDatabase::class])) {
            $this->seed([RoleSeeder::class, DocumentTypeSeeder::class, WorkingDaySettingSeeder::class]);
        }

        return $uses;
    }
}
