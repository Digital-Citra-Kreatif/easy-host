<?php

namespace Tests\Feature;

use App\Exceptions\SiteException;
use App\Services\ZipExtractor;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class ZipExtractorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/easyhost-zip-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return list<string> the unpacked files */
    private function extract(array $names): array
    {
        $zip = new ZipArchive;
        $zip->open($this->dir.'/upload.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($names as $name) {
            str_ends_with($name, '/') ? $zip->addEmptyDir($name) : $zip->addFromString($name, 'x', ZipArchive::FL_ENC_RAW);
        }
        $zip->close();
        app(ZipExtractor::class)->extract($this->dir.'/upload.zip', $this->dir.'/out');
        $files = array_map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()), File::allFiles($this->dir.'/out', true));
        sort($files);

        return $files;
    }

    #[DataProvider('accepted')]
    public function test_a_single_main_folder_becomes_the_site_root(array $names, array $expected): void
    {
        $this->assertSame($expected, $this->extract($names));
    }

    public static function accepted(): array
    {
        return [
            'no folder' => [['index.html', 'css/a.css'], ['css/a.css', 'index.html']],
            'one folder' => [['web/', 'web/index.html', 'web/css/a.css'], ['css/a.css', 'index.html']],
            'spaces' => [['My Site (1)/index.html'], ['index.html']],
            'macOS and Windows leftovers' => [['web/index.html', '.DS_Store', '__MACOSX/web/._index.html', 'desktop.ini', 'web/Desktop.ini', 'thumbs.db'], ['index.html']],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_refused_zip_says_what_to_change(array $names, string $message): void
    {
        try {
            $this->extract($names);
            $this->fail('Expected a refusal.');
        } catch (SiteException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertNotFalse(json_encode($e->getMessage()));
        }
        $this->assertDirectoryDoesNotExist($this->dir.'/out');
    }

    public static function refused(): array
    {
        return [
            'file next to the folder' => [['readme.txt', 'web/index.html'], 'in the folder "web", but the ZIP also has "readme.txt" outside it'],
            'second folder' => [['web/index.html', 'docs/a.txt'], 'the ZIP also has "docs/a.txt" outside it'],
            'too deep' => [['web/dist/index.html', 'web/package.json'], 'too deep in the ZIP, in "web/dist"'],
            'capitals at the top' => [['Index.html', 'a.css'], 'Rename "Index.html" to index.html'],
            'capitals in the folder' => [['web/INDEX.HTML', 'web/a.css'], 'Rename "web/INDEX.HTML" to index.html'],
            'no index' => [['web/home.html'], 'No index.html found in the ZIP'],
            'broken file name' => [["bad\xff.txt", 'web/index.html'], 'outside it'],
        ];
    }
}
