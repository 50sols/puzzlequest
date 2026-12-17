<?php
namespace Tests\Unit;

use App\Services\{Installer,SafeZip,Updates,Backups};
use PHPUnit\Framework\TestCase;

final class InstallerBackupPolicyTest extends TestCase {
    public function test_environment_rejects_newlines_and_invalid_keys(): void {
        $this->expectException(\RuntimeException::class);
        Installer::environment(['DB_HOST'=>"localhost\nAPP_DEBUG=true"]);
    }
    public function test_installer_environment_quotes_special_characters_without_newline(): void {
        $env=Installer::environment(['DB_PASSWORD'=>'abc$"\\def']);
        $this->assertStringContainsString('DB_PASSWORD=', $env);
        $this->assertStringNotContainsString("\nAPP_DEBUG",$env);
    }
    public function test_zip_traversal_and_windows_paths_are_rejected(): void {
        $zip=new SafeZip();
        foreach(['../secrets','.env/../foo','C:/windows','dir\\script.php'] as $path) {
            try {$zip->path($path);$this->fail('Unsafe path accepted: '.$path);}
            catch (\RuntimeException $e) {$this->assertNotSame('', $e->getMessage());}
        }
    }
    public function test_signed_vendor_storage_exception_is_exact_and_live_storage_is_still_protected(): void {
        $updater=new Updates(new SafeZip(),new Backups());
        $check=new \ReflectionMethod($updater,'allowed');
        $check->invoke($updater,'vendor/symfony/http-foundation/Session/Storage/Handler/PdoSessionHandler.php');
        foreach(['storage/app/private/secret.php','vendor/other/Storage/file.php',
            'vendor/symfony/http-foundation/Session/Storage/Handler/unknown.php',
            'resources/storage/file.php','vendor/.env','vendor/symfony/http-foundation/Session/Storage/Handler/../secret.php'] as $path){
            try{$check->invoke($updater,$path);$this->fail('Unsafe path accepted: '.$path);}
            catch(\RuntimeException $e){$this->assertNotSame('',$e->getMessage());}
        }
    }
}
