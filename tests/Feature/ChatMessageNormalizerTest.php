<?php

namespace Tests\Feature;

use App\Support\ChatMessageNormalizer;
use PHPUnit\Framework\TestCase;

class ChatMessageNormalizerTest extends TestCase
{
    public function test_normalizes_repeated_letters_accents_and_punctuation(): void
    {
        $this->assertSame('si', ChatMessageNormalizer::normalize('¿Siiii?'));
        $this->assertSame('no', ChatMessageNormalizer::normalize('NOOO!'));
        $this->assertSame('hola', ChatMessageNormalizer::normalize('Holaaa 😊'));
        $this->assertSame('menu', ChatMessageNormalizer::normalize('MENÚ'));
    }

    public function test_preserves_legitimate_double_consonants(): void
    {
        $this->assertSame('pollo', ChatMessageNormalizer::normalize('pollo'));
        $this->assertSame('perro', ChatMessageNormalizer::normalize('perro'));
        $this->assertSame('arroz', ChatMessageNormalizer::normalize('arroz'));
        $this->assertSame('calle', ChatMessageNormalizer::normalize('calle'));
    }

    public function test_detects_colombian_affirmations_and_negations(): void
    {
        $this->assertTrue(ChatMessageNormalizer::isAffirmative('hágale'));
        $this->assertTrue(ChatMessageNormalizer::isAffirmative('de una'));
        $this->assertTrue(ChatMessageNormalizer::isAffirmative('sisas'));
        $this->assertTrue(ChatMessageNormalizer::isAffirmative('si por favor'));
        $this->assertFalse(ChatMessageNormalizer::isAffirmative('no'));
        $this->assertTrue(ChatMessageNormalizer::isNegative('nel'));
        $this->assertTrue(ChatMessageNormalizer::isCancel('ya no quiero'));
    }

    public function test_detects_intentions_tolerating_typos(): void
    {
        $this->assertTrue(ChatMessageNormalizer::isMenuRequest('¿Tienen mení?'));
        $this->assertTrue(ChatMessageNormalizer::isGreeting('Holaaa'));
        $this->assertTrue(ChatMessageNormalizer::isOrderIntent('kiero un pargo'));
        $this->assertTrue(ChatMessageNormalizer::isUncertain('no sé'));
        $this->assertTrue(ChatMessageNormalizer::isNoMoreItems('esooo es todo'));
        $this->assertFalse(ChatMessageNormalizer::isAffirmative('no sé'));
    }
}
