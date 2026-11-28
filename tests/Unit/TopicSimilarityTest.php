<?php

namespace Kit\WebContent\Tests\Unit;

use Kit\WebContent\Services\TopicSimilarity;
use Kit\WebContent\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TopicSimilarityTest extends TestCase
{
    public static function sameTopics(): array
    {
        return [
            'exact slug' => ['uk-storage-prices-2026', null, 'uk-storage-prices-2026', null],
            'reworded: costs vs pricing' => ['uk-storage-costs-guide', null, 'uk-storage-pricing-guide-2026', null],
            'hk / hong-kong' => ['hong-kong-relocation-checklist', null, 'hk-relocation-checklist-expats', null],
            'regulation family' => ['hk-relocation-visa-guide-2026', null, 'hk-relocation-compliance-checklist', null],
            'legal/customs = compliance' => ['hong-kong-relocation-legal-checklist', null, 'hk-relocation-customs-checklist', null],
            'generic vs specific compliance' => ['relocating-to-hk-checklist', null, 'hk-relocation-regulations-guide', null],
            'children' => ['hk-relocation-child-guidelines', null, 'hk-relocation-child-compliance-guide', null],
        ];
    }

    #[DataProvider('sameTopics')]
    public function test_treats_rewordings_as_the_same_topic(string $a, ?string $ta, string $b, ?string $tb): void
    {
        $this->assertTrue(TopicSimilarity::isSameTopic($a, $ta, $b, $tb));
        $this->assertTrue(TopicSimilarity::isSameTopic($b, $tb, $a, $ta), 'symmetric');
    }

    public static function differentTopics(): array
    {
        return [
            'market vs pricing' => ['uk-storage-market-2026', null, 'uk-storage-pricing-guide-2026', null],
            'child vs generic' => ['hk-relocation-child-compliance-guide', null, 'hk-relocation-compliance-checklist', null],
            'immigration vs relocation compliance' => ['hk-immigration-residency-guide', null, 'hk-relocation-compliance-checklist', null],
            'office vs residential' => ['office-relocation-checklist', null, 'relocation-checklist', null],
            'uk vs hk' => ['uk-storage-market-2026', null, 'hk-storage-market-2026', null],
            'unrelated' => ['london-rate', null, 'toronto-rate', null],
        ];
    }

    #[DataProvider('differentTopics')]
    public function test_keeps_distinct_topics_apart(string $a, ?string $ta, string $b, ?string $tb): void
    {
        $this->assertFalse(TopicSimilarity::isSameTopic($a, $ta, $b, $tb));
        $this->assertFalse(TopicSimilarity::isSameTopic($b, $tb, $a, $ta), 'symmetric');
    }

    public function test_title_brand_suffix_does_not_change_the_topic(): void
    {
        $score = TopicSimilarity::score(
            'uk-storage-pricing-guide-2026', 'UK Storage Pricing Guide 2026 | YourBrand Movers - Hong Kong',
            'uk-storage-costs-guide', 'UK 2026',
        );

        $this->assertGreaterThanOrEqual(0.6, $score);
    }

    public function test_title_is_used_when_the_slug_is_too_terse(): void
    {
        $this->assertTrue(TopicSimilarity::isSameTopic('pl', 'Relocating children to Hong Kong: legal checklist', 'hk-relocation-child-guidelines', null));
    }

    public function test_years_and_filler_words_are_ignored(): void
    {
        $this->assertSame(['uk', 'storage', 'price'], TopicSimilarity::tokens('uk-storage-prices-2026-guide'));
    }
}
