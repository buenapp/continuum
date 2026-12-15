<?php

namespace Continuum\Tests;

use PHPUnit\Framework\TestCase;
use Enchilada\Tortilla\SessionStore;

class SessionStoreTest extends TestCase {

    private string $base = '';

    protected function setUp(): void {
        $this->base = sys_get_temp_dir() . '/continuum-session-store-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void {
        $this->removeTree($this->base);
    }

    private function removeTree(string $path): void {
        if (is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    public function testCreateStoresAValidSessionAndExistsReadsIt(): void {
        $store = new SessionStore($this->base . '/mcp-sessions');
        $id = $store->create();

        $this->assertTrue(SessionStore::isValidId($id));
        $this->assertFileExists($store->directory() . '/' . $id);
        $this->assertTrue($store->exists($id));
    }

    public function testDirectoryIsCreatedPrivate(): void {
        $store = new SessionStore($this->base . '/mcp-sessions');
        $store->create();

        $this->assertSame('0700', substr(sprintf('%o', fileperms($store->directory())), -4));
    }

    public function testMalformedIdsAreNeverTreatedAsSessions(): void {
        $store = new SessionStore($this->base . '/mcp-sessions');
        $store->create();

        $this->assertFalse($store->exists('../../etc/passwd'));
        $this->assertFalse($store->exists('not-a-session-id'));
        $this->assertFalse($store->exists(''));
    }

    public function testDeleteRemovesTheSessionAndIgnoresUnknownIds(): void {
        $store = new SessionStore($this->base . '/mcp-sessions');
        $id = $store->create();

        $store->delete($id);
        $this->assertFalse($store->exists($id));

        $store->delete('not-a-session-id');
        $store->delete('../../etc/passwd');
        $this->assertTrue(true);
    }

    public function testExpiredSessionsAreRemovedOnLookup(): void {
        $store = new SessionStore($this->base . '/mcp-sessions', 60);
        $id = $store->create();
        $file = $store->directory() . '/' . $id;
        touch($file, time() - 3600);
        clearstatcache(true, $file);

        $this->assertFalse($store->exists($id));
        $this->assertFileDoesNotExist($file);
    }

    public function testZeroTtlKeepsSessionsUntilDeleted(): void {
        $store = new SessionStore($this->base . '/mcp-sessions', 0);
        $id = $store->create();
        $file = $store->directory() . '/' . $id;
        touch($file, time() - 86400 * 365);
        clearstatcache(true, $file);

        $this->assertTrue($store->exists($id));
    }

    public function testSweepRemovesExpiredSessionsAndAbandonedTempFiles(): void {
        $store = new SessionStore($this->base . '/mcp-sessions', 60);
        $live = $store->create();
        $expired = $store->create();
        $dir = $store->directory();

        touch($dir . '/' . $expired, time() - 3600);
        $abandoned = $dir . '/.tmp-' . bin2hex(random_bytes(32));
        file_put_contents($abandoned, (string) time());
        touch($abandoned, time() - 3600);
        clearstatcache();

        $removed = $store->sweep();

        $this->assertSame(2, $removed);
        $this->assertFileDoesNotExist($dir . '/' . $expired);
        $this->assertFileDoesNotExist($abandoned);
        $this->assertTrue($store->exists($live));
    }

    public function testCreateFailsLoudlyWhenTheDirectoryCannotBeCreated(): void {
        $blocker = $this->base;
        file_put_contents($blocker, 'not a directory');
        $store = new SessionStore($blocker . '/mcp-sessions');

        $this->expectException(\RuntimeException::class);
        $store->create();
    }

    public function testCreateLeavesNoFileBehindWhenTheDirectoryIsMissingAndUncreatable(): void {
        $blocker = $this->base;
        file_put_contents($blocker, 'not a directory');
        $store = new SessionStore($blocker . '/mcp-sessions');

        try {
            $store->create();
            $this->fail('create() must throw when the session directory is unavailable');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot create session directory', $e->getMessage());
        }
        $this->assertFileDoesNotExist($blocker . '/mcp-sessions');
    }

    public function testNegativeTtlIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        new SessionStore($this->base . '/mcp-sessions', -1);
    }
}
