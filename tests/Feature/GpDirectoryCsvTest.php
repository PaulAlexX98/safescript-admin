<?php

namespace Tests\Feature;

use App\Filament\Resources\GpContacts\Pages\ListGpContacts;
use App\Models\GpContact;
use App\Models\User;
use App\Services\GpDirectoryCsv;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class GpDirectoryCsvTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_16_000000_create_gp_contacts_table.php']);
    }

    public function test_import_skips_existing_addresses_and_never_replaces_their_email(): void
    {
        $csv = "\xEF\xBB\xBFGP surgery address,GP email\r\n"
            ."\"Oak Surgery, 1 High Street\",shared@example.test\r\n"
            ."\"OAK SURGERY — 1 HIGH STREET\",SHARED@example.test\r\n"
            ."\"Oak Surgery, 1 High Street\",different@example.test\r\n"
            ."\"Elm Surgery, 2 High Street\",shared@example.test\r\n"
            ."\"Ash Surgery, 3 High Street\",invalid\r\n";

        $this->assertSame(['added' => 2, 'duplicates' => 1, 'conflicts' => 1, 'invalid' => 1], $this->import($csv));
        $this->assertSame(['added' => 0, 'duplicates' => 3, 'conflicts' => 1, 'invalid' => 1], $this->import($csv));
        $this->assertDatabaseCount('gp_contacts', 2);
        $this->assertSame('shared@example.test', GpContact::emailForAddress('Oak Surgery, 1 High Street'));
    }

    public function test_directory_actions_are_available_and_export_round_trips(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs((new User)->forceFill(['id' => 42, 'is_staff' => true]));
        $csv = UploadedFile::fake()->createWithContent(
            'gp-directory.csv',
            "GP email,GP surgery address\r\ntest@example.test,\"+Oak Surgery, 1 High Street\"\r\n",
        );

        Livewire::test(ListGpContacts::class)
            ->assertSee('GP Directory')
            ->callAction('importCsv', data: ['csv' => $csv])
            ->assertHasNoActionErrors()
            ->assertNotified('GP directory import finished')
            ->callAction('exportCsv')
            ->assertFileDownloaded('gp-directory.csv');

        $stream = fopen('php://temp', 'w+');
        app(GpDirectoryCsv::class)->export($stream);
        rewind($stream);
        $export = stream_get_contents($stream);
        fclose($stream);

        $this->assertStringStartsWith("\"GP surgery address\",\"GP email\"\n", $export);
        $this->assertStringContainsString("'+Oak Surgery, 1 High Street", $export);
        $this->assertSame(['added' => 0, 'duplicates' => 1, 'conflicts' => 0, 'invalid' => 0], $this->import($export));
    }

    public function test_import_requires_the_gp_directory_headers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->import("Name,Email\nOak Surgery,test@example.test\n");
    }

    private function import(string $csv): array
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $csv);
        rewind($stream);

        try {
            return app(GpDirectoryCsv::class)->import($stream, 42);
        } finally {
            fclose($stream);
        }
    }
}
