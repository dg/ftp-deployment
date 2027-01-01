<?php declare(strict_types=1);

use Deployment\{PhpsecServer, ServerException};
use phpseclib3\Net\SFTP;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


class FakeSftp extends SFTP
{
	/** @var string[] */
	public array $log = [];


	public function __construct(
		/** @var array<string, int> path => permissions */
		public array $files,
		private readonly bool $chmodAllowed = true,
	) {
	}


	public function __destruct()
	{
	}


	public function file_exists($path)
	{
		return isset($this->files[$path]);
	}


	public function fileperms($path)
	{
		return $this->files[$path];
	}


	public function chmod($mode, $filename, $recursive = false)
	{
		$this->log[] = sprintf('chmod %o %s', $mode, $filename);
		return $this->chmodAllowed;
	}


	public function delete($path, $recursive = true)
	{
		$this->log[] = "delete $path";
		unset($this->files[$path]);
		return true;
	}


	public function rename($oldname, $newname)
	{
		$this->log[] = "rename $oldname $newname";
		return true;
	}


	public function exec($command, $callback = null)
	{
		return false;
	}
}


function createServer(FakeSftp $sftp): PhpsecServer
{
	$server = new PhpsecServer('phpsec://user@example.com');
	(fn() => $this->sftp = $sftp)->call($server);
	return $server;
}


test('permissions of the replaced file are set before it is deleted', function () {
	$sftp = new FakeSftp(['/file' => 0o100754, '/file.deploytmp' => 0o100600]);
	createServer($sftp)->renameFile('/file.deploytmp', '/file');
	Assert::same([
		'chmod 754 /file.deploytmp',
		'delete /file',
		'rename /file.deploytmp /file',
	], $sftp->log);
});


test('refused chmod keeps the replaced file', function () {
	$sftp = new FakeSftp(['/file' => 0o100754, '/file.deploytmp' => 0o100600], chmodAllowed: false);
	Assert::exception(
		fn() => createServer($sftp)->renameFile('/file.deploytmp', '/file'),
		ServerException::class,
		'Unable to chmod file',
	);
	Assert::same(['chmod 754 /file.deploytmp'], $sftp->log);
	Assert::true(isset($sftp->files['/file']));
});


test('repeated attempt after a refused chmod keeps the replaced file', function () {
	$sftp = new FakeSftp(['/file' => 0o100754, '/file.deploytmp' => 0o100600], chmodAllowed: false);
	$server = createServer($sftp);
	for ($i = 0; $i < 2; $i++) {
		Assert::exception(fn() => $server->renameFile('/file.deploytmp', '/file'), ServerException::class);
	}
	Assert::true(isset($sftp->files['/file']));
});


test('same permissions are not set again', function () {
	$sftp = new FakeSftp(['/file' => 0o100644, '/file.deploytmp' => 0o100644], chmodAllowed: false);
	createServer($sftp)->renameFile('/file.deploytmp', '/file');
	Assert::same(['delete /file', 'rename /file.deploytmp /file'], $sftp->log);
});


test('new file is only renamed', function () {
	$sftp = new FakeSftp(['/file.deploytmp' => 0o100600]);
	createServer($sftp)->renameFile('/file.deploytmp', '/file');
	Assert::same(['rename /file.deploytmp /file'], $sftp->log);
});
