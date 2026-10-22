<?php

use App\Models\Page;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dataPath = sys_get_temp_dir().'/swag-backup-test-'.bin2hex(random_bytes(4));
    config()->set('swag.data_path', $this->dataPath);
});

afterEach(fn () => File::deleteDirectory($this->dataPath));

it('writes a readable snapshot', function () {
    Page::factory()->create(['title' => 'Snapshot Me']);

    $this->artisan('swag:backup')->expectsOutputToContain('Snapshot written')->assertSuccessful();

    $files = glob($this->dataPath.'/backups/swag-*.sqlite');
    expect($files)->toHaveCount(1)
        ->and(substr(sprintf('%o', fileperms($files[0])), -3))->toBe('600');

    Config::set('database.connections.snapshot', ['driver' => 'sqlite', 'database' => $files[0]]);
    expect(DB::connection('snapshot')->table('pages')->value('title'))->toBe('Snapshot Me');
});

it('keeps only the newest', function () {
    foreach (range(1, 3) as $i) {
        $this->travel(1)->seconds();
        $this->artisan('swag:backup', ['--keep' => 2])->assertSuccessful();
    }

    expect(glob($this->dataPath.'/backups/swag-*.sqlite'))->toHaveCount(2);
});

it('refuses to overwrite an existing snapshot', function () {
    $this->freezeTime();
    $this->artisan('swag:backup')->assertSuccessful();

    $this->artisan('swag:backup')->assertFailed();

    expect(glob($this->dataPath.'/backups/swag-*.sqlite'))->toHaveCount(1);
});
