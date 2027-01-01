<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminImportFilenamePresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_worklist_renders_complete_long_filename_in_visible_cell(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $filename = 'bao-cao-doi-soat-hoa-hong-shopee-affiliate-thang-12-2026-kiem-tra-chi-tiet.xlsx';
        ImportBatch::create([
            'filename' => $filename,
            'uploaded_by' => $admin->id,
            'total_rows' => 120,
            'inserted_rows' => 110,
            'updated_rows' => 8,
            'cancelled_rows' => 2,
            'clawback_rows' => 1,
            'skipped_rows' => 0,
            'total_delta_vnd' => 1250000,
        ]);

        $response = $this->actingAsVerifiedAdmin($admin)->get('/admin/import-batches')->assertOk();
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $cell = $xpath->query('//td[contains(concat(" ", normalize-space(@class), " "), " fi-ta-cell-filename ")]')->item(0);

        $this->assertNotNull($cell);
        $this->assertStringContainsString($filename, $cell->textContent);
    }
}
