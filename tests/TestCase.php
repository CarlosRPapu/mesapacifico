<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // La geocodificación externa (Nominatim) se desactiva por defecto en
        // pruebas. Los tests que la necesiten la habilitan y simulan la API.
        config(['services.geocoding.enabled' => false]);
    }
}
