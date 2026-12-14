<?php

namespace Tests\Unit;

use App\Models\LegalSourceSection;
use App\Services\Ai\Legal\ActNames;
use App\Services\Ai\Legal\CitationExtractor;
use PHPUnit\Framework\TestCase;

/** Phase 10: legal references found in AI answers (English and Hindi). */
class CitationExtractorTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function extract(string $text): array
    {
        return collect((new CitationExtractor)->extract($text))->keyBy(fn ($c) => $c['kind'].':'.($c['section'] ?? $c['text']))->all();
    }

    public function test_statutes_in_english(): void
    {
        $found = $this->extract('Bail under S. 438 CrPC and u/s 138 NI Act; Sections 318 and 316(2) of the Bharatiya Nyaya Sanhita, 2023; BNS Section 103; Article 21 of the Constitution; Section 9 alone.');

        $this->assertSame('CrPC', $found['statute:438']['act']);
        $this->assertSame('NI Act', $found['statute:138']['act']);
        $this->assertSame('Bharatiya Nyaya Sanhita, 2023', $found['statute:318']['act']);
        $this->assertSame('Bharatiya Nyaya Sanhita, 2023', $found['statute:316(2)']['act']);
        $this->assertSame('BNS', $found['statute:103']['act']);
        $this->assertSame('Constitution of India', $found['statute:21']['act']);
        $this->assertNull($found['statute:9']['act']);
    }

    public function test_statutes_as_people_type_them_without_capitals_and_in_roman_hindi(): void
    {
        $found = $this->extract('what is section 302 ipc and section 498a of the IPC? dhara 420 IPC; BNS ki dhara 103; anuchhed 21; article 14; dhara 210 kya hai');

        $this->assertSame('ipc', $found['statute:302']['act']);
        $this->assertSame('IPC', $found['statute:498a']['act']);
        $this->assertSame('IPC', $found['statute:420']['act']);
        $this->assertSame('BNS', $found['statute:103']['act']);
        $this->assertSame('Constitution of India', $found['statute:21']['act']);
        $this->assertSame('Constitution of India', $found['statute:14']['act']);
        $this->assertNull($found['statute:210']['act']);
        $this->assertSame('indian penal code', ActNames::normalize('ipc'));
    }

    public function test_party_names_with_an_alias_sign_and_long_names_are_kept_whole(): void
    {
        $found = $this->extract('See (Vijay Singh @ Vijay Kr. Sharma v. The State of Bihar, 2024 INSC 735) and Society for Enlightenment and Voluntary Action & Anr. v. Union of India & Ors. on the point.');

        $this->assertArrayHasKey('judgment:Vijay Singh @ Vijay Kr. Sharma v. The State of Bihar', $found);
        $this->assertArrayHasKey('judgment:Society for Enlightenment and Voluntary Action & Anr v. Union of India & Ors', $found);
        $this->assertArrayHasKey('judgment:2024 INSC 735', $found);
    }

    public function test_statutes_in_hindi(): void
    {
        $found = $this->extract('भारतीय न्याय संहिता की धारा 318 और धारा 103 भारतीय न्याय संहिता लागू होगी। अनुच्छेद 21 देखें।');

        $this->assertSame('भारतीय न्याय संहिता', $found['statute:318']['act']);
        $this->assertSame('भारतीय न्याय संहिता', $found['statute:103']['act']);
        $this->assertSame('Constitution of India', $found['statute:21']['act']);
        $this->assertSame('bharatiya nyaya sanhita', ActNames::normalize('भारतीय न्याय संहिता'));

        $withYear = $this->extract('अपराध भारतीय न्याय संहिता 2023 की धारा 318 के तहत है।');
        $this->assertSame('भारतीय न्याय संहिता', $withYear['statute:318']['act']);
        $this->assertCount(1, $withYear, 'the act-less "धारा 318" match is dropped');
    }

    public function test_judgments_by_citation_and_party_names(): void
    {
        $found = $this->extract('In Arnesh Kumar v. State of Bihar, (2014) 8 SCC 273, and Justice K.S. Puttaswamy vs. Union of India (AIR 2017 SC 4161; 2023 INSC 123; 2024 SCC OnLine SC 12). The court agreed.');

        $this->assertSame(['Arnesh Kumar', 'State of Bihar'], $found['judgment:Arnesh Kumar v. State of Bihar']['parties']);
        $this->assertArrayHasKey('judgment:Justice K.S. Puttaswamy v. Union of India', $found);
        foreach (['(2014) 8 SCC 273', 'AIR 2017 SC 4161', '2023 INSC 123', '2024 SCC OnLine SC 12'] as $citation) {
            $this->assertArrayHasKey('judgment:'.$citation, $found, $citation);
        }
    }

    public function test_act_names_and_section_keys_normalize(): void
    {
        $this->assertSame('bharatiya nyaya sanhita', ActNames::normalize('The Bharatiya Nyaya Sanhita, 2023'));
        $this->assertSame('code of criminal procedure', ActNames::normalize('Cr.P.C.'));
        $this->assertSame('438', LegalSourceSection::key('438(1)'));
        $this->assertSame('21a', LegalSourceSection::key('Article 21A'));
        $this->assertSame('103', LegalSourceSection::key('धारा 103'));
    }
}
