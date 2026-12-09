<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    private ?string $sitesPath = null;

    /**
     * Every test gets its own empty sites folder: the preview sync deletes deployment
     * folders its database doesn't know, so a test must never point at real site files.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesPath = sys_get_temp_dir().'/easyhost-tests-'.bin2hex(random_bytes(6));
        config()->set('easyhost.sites_path', $this->sitesPath);
    }

    protected function tearDown(): void
    {
        if ($this->sitesPath !== null) {
            File::deleteDirectory($this->sitesPath);
        }
        parent::tearDown();
    }
}
