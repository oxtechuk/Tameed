<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use ReflectionClass;
use ReflectionMethod;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        $this->skipWhenRequiredModuleIsMissing();

        parent::setUp();
    }

    /**
     * Honour #[RequiresModule('Name')] on the test class or method.
     */
    private function skipWhenRequiredModuleIsMissing(): void
    {
        $attributes = (new ReflectionClass($this))->getAttributes(RequiresModule::class);

        if (method_exists($this, $this->name())) {
            $attributes = [...$attributes, ...(new ReflectionMethod($this, $this->name()))->getAttributes(RequiresModule::class)];
        }

        foreach ($attributes as $attribute) {
            $directory = $attribute->newInstance()->directory;

            if (! is_file(dirname(__DIR__).'/app/Modules/'.$directory.'/module.json')) {
                $this->markTestSkipped("Module {$directory} is not installed.");
            }
        }
    }
}
