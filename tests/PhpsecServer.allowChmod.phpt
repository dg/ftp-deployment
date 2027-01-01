<?php declare(strict_types=1);

use Deployment\PhpsecServer;
use phpseclib3\Net\SFTP;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


class FakeSftp extends SFTP
{
	/** @var string[] */
	public array $log = [];


	public function __construct()
	{
	}


	public function __destruct()
	{
	}


	public function file_exists($path)
	{
		return $path === '/file';
	}


	public function fileperms($path)
	{
		return $path === '/file' ? 0o100754 : 0o100644;
	}


	public function chmod($mode, $filename, $recursive = false)
	{
		$this->log[] = 'chmod';
		return true;
	}


	public function delete($path, $recursive = true)
	{
		$this->log[] = 'delete';
		return true;
	}


	public function rename($oldname, $newname)
	{
		$this->log[] = 'rename';
		return true;
	}


	public function mkdir($dir, $mode = -1, $recursive = false)
	{
		$this->log[] = 'mkdir';
		return true;
	}
}


/** @return string[] */
function getOperations(bool $allowChmod): array
{
	$sftp = new FakeSftp;
	$server = new PhpsecServer('phpsec://user@example.com');
	$server->allowChmod = $allowChmod;
	(fn() => $this->sftp = $sftp)->call($server);
	$server->renameFile('/file.deploytmp', '/file');
	$server->createDir('/dir');
	sort($sftp->log);
	return $sftp->log;
}


test('permissions are changed by default', function () {
	Assert::same(['chmod', 'chmod', 'delete', 'mkdir', 'rename'], getOperations(allowChmod: true));
});


test('allowChmod=false never changes permissions', function () {
	Assert::same(['delete', 'mkdir', 'rename'], getOperations(allowChmod: false));
});
