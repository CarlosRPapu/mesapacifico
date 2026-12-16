<?php

namespace Tests\Feature;

use Tests\TestCase;

class LegalPagesTest extends TestCase
{
    public function test_terms_page_is_public_and_renders(): void
    {
        $response = $this->get('/terminos');

        $response->assertOk();
        $response->assertSee('Términos y Condiciones');
        $response->assertSee('herramienta tecnológica');
        $response->assertSee(route('legal.privacy'));
    }

    public function test_privacy_page_is_public_and_renders(): void
    {
        $response = $this->get('/privacidad');

        $response->assertOk();
        $response->assertSee('Política de Privacidad');
        $response->assertSee('Ley 1581 de 2012');
        $response->assertSee('No vendemos');
        $response->assertSee(route('legal.terms'));
    }
}
