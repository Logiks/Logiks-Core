<?php
/**
 * Tests for api/helpers/attachments.php (upload, link and delete attachments).
 *
 * @package    Logiks
 * @subpackage Tests
 * @version    6.0
 */

use PHPUnit\Framework\TestCase;

// Replace the pieces of the helper that need a booted framework or a real HTTP upload.
if (!function_exists('attachmentConfig')) {
	function attachmentConfig() { return $GLOBALS['__att']['cfg']; }
	function attachmentUserLoggedIn() { return $GLOBALS['__att']['login']; }
	function attachmentDb($cfg) { return $GLOBALS['__att']['db']; }
	function attachmentMoveUploadedFile($from, $to) { return copy($from, $to); }
}

class AttachmentsTest extends TestCase {

	protected $root;

	protected function setUp(): void {
		parent::setUp();
		if (!class_exists('SQLite3')) $this->markTestSkipped('SQLite3 not available');

		$this->root = sys_get_temp_dir() . '/logiks_att_' . uniqid();
		mkdir($this->root . '/usermedia', 0777, true);
		if (!defined('APPROOT')) define('APPROOT', $this->root . '/');
		if (!defined('APPS_USERDATA_FOLDER')) define('APPS_USERDATA_FOLDER', 'usermedia/');
		// APPROOT is a constant: keep one folder for the whole run and clean it per test
		$this->root = rtrim(APPROOT, '/');
		@mkdir($this->root . '/usermedia', 0777, true);

		$link = new SQLite3(':memory:');
		$link->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, documents TEXT, secret TEXT)');
		$link->exec("INSERT INTO orders (id, documents, secret) VALUES (1, 'attachments/keep.png,attachments/old.png', 'x')");
		$link->exec('CREATE TABLE files (id INTEGER PRIMARY KEY, datestamp TEXT, title TEXT, txt_data TEXT, file_name TEXT, file_data BLOB, file_type TEXT, file_size INTEGER, remarks TEXT, tags TEXT, meta TEXT, site TEXT, userid TEXT, doc TEXT, doe TEXT)');
		$db = new class($link) {
			private $l;
			public function __construct($l) { $this->l = $l; }
			public function dbLink() { return $this->l; }
			public function dbParams($k) { return ''; }
		};
		$GLOBALS['__att'] = [
			'login' => true,
			'db' => $db,
			'link' => $link,
			'cfg' => ['db' => 'app', 'targets' => ['orders' => ['documents']], 'db_stores' => ['files'],
				'folders' => ['attachments'], 'extensions' => ['jpg', 'png', 'txt', 'pdf']],
		];
		$_POST = [];
		$_FILES = [];
		$_SESSION['SESS_USER_ID'] = 'tester';

		require_once ROOT . 'api/helpers/attachments.php';
	}

	protected function tearDown(): void {
		foreach ((array) glob(APPROOT . 'usermedia/*/*') as $f) @unlink($f);
		foreach ((array) glob(APPROOT . 'usermedia/*', GLOB_ONLYDIR) as $d) @rmdir($d);
		parent::tearDown();
	}

	protected function png(): string {
		return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
	}

	protected function upload(string $name, string $content, string $src = ''): array {
		$tmp = tempnam(sys_get_temp_dir(), 'up');
		file_put_contents($tmp, $content);
		return ['name' => $name, 'type' => 'x', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content), 'src' => $src];
	}

	public function testPngIsStoredWithGeneratedNameInsideTheAllowedFolder() {
		$link = moveFile($this->upload('My Photo.PNG', $this->png()));
		$this->assertIsString($link);
		$this->assertMatchesRegularExpression('#^attachments/[0-9a-f]{32}-My_Photo\.png$#', $link);
		$this->assertFileExists(APPROOT . 'usermedia/' . $link);
	}

	public function testDisguisedPhpFileIsRejected() {
		$r = moveFile($this->upload('shell.png', '<?php system($_GET["c"]);'));
		$this->assertSame(['Error' => 'File Type Not Allowed.'], $r);
	}

	public function testExecutableExtensionIsRejected() {
		$this->assertSame(['Error' => 'File Type Not Allowed.'], moveFile($this->upload('shell.php', $this->png())));
		$this->assertSame(['Error' => 'File Type Not Allowed.'], moveFile($this->upload('shell.php.png.phtml', $this->png())));
	}

	public function testOversizeUploadIsRejected() {
		$f = $this->upload('big.png', $this->png());
		$f['size'] = 17000000;
		$this->assertSame(['Error' => 'File Size Is More Then Max.'], moveFile($f));
	}

	public function testStorageFolderMustBeOnTheAllowList() {
		foreach (['fs#../../etc/', 'fs#/tmp', 'fs#other/', 'db#users', 'db#files; DROP TABLE x', 'bogus'] as $src) {
			$this->assertSame(['Error' => 'StorageType Not Supported.'], moveFile($this->upload('a.png', $this->png(), $src)), $src);
		}
	}

	public function testDatabaseStorageUsesBoundParameters() {
		$name = "x'); DROP TABLE files;--.txt";
		$id = moveFile($this->upload($name, "hello 'world'", 'db#files'));
		$this->assertSame(1, $id);
		$row = $GLOBALS['__att']['link']->querySingle('SELECT file_name || "|" || file_type || "|" || txt_data FROM files', false);
		$this->assertStringContainsString("hello 'world'", $row);
		$this->assertSame(1, (int) $GLOBALS['__att']['link']->querySingle('SELECT count(*) FROM files'), 'table intact');
	}

	public function testProcessAttachmentsLinksFilesToTheRecord() {
		$_POST = ['forTable' => 'orders', 'forIDVal' => '1'];
		$f = $this->upload('a.png', $this->png());
		$_FILES = ['documents' => ['name' => $f['name'], 'type' => 'x', 'tmp_name' => $f['tmp_name'], 'error' => 0, 'size' => $f['size']]];
		ob_start();
		processAttachments();
		$out = ob_get_clean();
		$this->assertSame("<script>parent.uploadComplete(\"\");</script>", $out);
		$docs = $GLOBALS['__att']['link']->querySingle('SELECT documents FROM orders WHERE id=1');
		$this->assertMatchesRegularExpression('#^attachments/[0-9a-f]{32}-a\.png$#', $docs);
	}

	public function testProcessAttachmentsRefusesColumnsThatAreNotAllowListed() {
		$_POST = ['forTable' => 'orders', 'forIDVal' => '1'];
		$f = $this->upload('a.png', $this->png());
		$_FILES = ['secret' => ['name' => $f['name'], 'type' => 'x', 'tmp_name' => $f['tmp_name'], 'error' => 0, 'size' => $f['size']]];
		ob_start();
		processAttachments();
		$out = ob_get_clean();
		$this->assertStringContainsString('Failed To Attach 1 Documents.', $out);
		$this->assertSame('x', $GLOBALS['__att']['link']->querySingle('SELECT secret FROM orders WHERE id=1'));
	}

	public function testDeleteRemovesFileAndOnlyThatLink() {
		$link = moveFile($this->upload('a.png', $this->png()));
		$GLOBALS['__att']['link']->exec("UPDATE orders SET documents='attachments/keep.png,$link' WHERE id=1");
		$_POST = ['path' => $link, 'forTable' => 'orders', 'forIDVal' => '1', 'name' => 'documents'];
		$this->assertSame([], deleteAttachments());
		$this->assertFileDoesNotExist(APPROOT . 'usermedia/' . $link);
		$this->assertSame('attachments/keep.png', $GLOBALS['__att']['link']->querySingle('SELECT documents FROM orders WHERE id=1'));
	}

	public function testDeleteRejectsPathTraversal() {
		$secret = APPROOT . 'secret.txt';
		file_put_contents($secret, 'do not delete');
		foreach (['../secret.txt', 'attachments/../../secret.txt', '/etc/passwd', "attachments/a\0.png", '..'] as $p) {
			$_POST = ['path' => $p];
			$r = deleteAttachments();
			$this->assertArrayHasKey('Error:FilePath', $r, $p);
		}
		$this->assertFileExists($secret);
		@unlink($secret);
	}

	public function testDeleteRefusesTargetsNotOnTheAllowList() {
		$link = moveFile($this->upload('a.png', $this->png()));
		$_POST = ['path' => $link, 'forTable' => 'orders', 'forIDVal' => '1', 'name' => 'secret'];
		$this->assertArrayHasKey('Error:UpdateTarget', deleteAttachments());
		$_POST = ['path' => $link, 'forTable' => 'orders; DROP TABLE orders', 'forIDVal' => '1', 'name' => 'documents'];
		$this->assertArrayHasKey('Error:UpdateTarget', deleteAttachments());
		$this->assertSame(1, (int) $GLOBALS['__att']['link']->querySingle('SELECT count(*) FROM orders'));
	}

	public function testLoggedOutUsersCannotUseTheFunctions() {
		$GLOBALS['__att']['login'] = false;
		$this->assertArrayHasKey('Error:Access', deleteAttachments());
		ob_start();
		$this->assertFalse(processAttachments());
		$this->assertStringContainsString('Please log in', ob_get_clean());
	}
}
