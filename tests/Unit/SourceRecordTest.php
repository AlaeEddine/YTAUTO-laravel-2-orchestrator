<?php

namespace Tests\Unit;

use App\Support\SourceRecord;
use PHPUnit\Framework\TestCase;

class SourceRecordTest extends TestCase
{
    public function test_noisy_location_is_cleaned_without_losing_the_salary(): void
    {
        $record = new SourceRecord('229', 'job_offers_published', 'job_offer', [
            'title' => 'Conducteur des travaux bâtiment TCE',
            'location' => 'KHENIFRA Salaire mensuel : 14 000 DHS',
            'salary' => '',
        ], []);

        $this->assertSame('KHENIFRA', $record->field('location'));
        $this->assertSame('14 000 DHS', $record->field('salary'));
    }

    public function test_existing_salary_is_never_overwritten(): void
    {
        $record = new SourceRecord('1', 'job_offers_published', 'job_offer', [
            'location' => 'RABAT Salaire mensuel : 9 000 DHS',
            'salary' => '20 000 MAD',
        ], []);

        $this->assertSame('20 000 MAD', $record->field('salary'));
    }

    public function test_a_plain_digit_in_a_city_is_never_a_salary(): void
    {
        $record = new SourceRecord('2', 'job_offers_published', 'job_offer', [
            'location' => 'Casablanca 2',
            'salary' => '',
        ], []);

        $this->assertSame('Casablanca 2', $record->field('location'));
        $this->assertSame('', $record->field('salary'));
    }

    public function test_arabic_amount_is_kept(): void
    {
        $record = new SourceRecord('3', 'job_offers_published', 'job_offer', [
            'location' => 'خنيفرا راتب ١٤٠٠٠ درهم',
            'salary' => '',
        ], []);

        $this->assertSame('١٤٠٠٠ درهم', $record->field('salary'));
        $this->assertSame('خنيفرا', $record->field('location'));
    }

    public function test_offer_url_is_never_truncated_by_the_prose_cleaner(): void
    {
        // Une URL longue était coupée à 400 caractères par le filtre de
        // prose, ce qui produisait un lien YouTube non cliquable.
        $url = 'https://www.dreamjob.ma/emploi/'.str_repeat('offre-', 80).'casablanca/';

        $record = new SourceRecord('4', 'job_offers_published', 'job_offer', [
            'url' => $url,
            'title' => 'Commercial',
        ], []);

        $this->assertSame($url, $record->field('url'));
        $this->assertGreaterThan(400, mb_strlen($record->field('url')));
    }
}
