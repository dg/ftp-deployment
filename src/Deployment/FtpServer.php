<?php declare(strict_types=1);

/**
 * FTP Deployment
 *
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Deployment;


/**
 * FTP server.
 */
class FtpServer extends BaseServer
{
	/** seconds without any progress after which an upload fails */
	private const Timeout = 90;

	/** nanoseconds between the progress callbacks, which also check for Ctrl+C */
	private const ProgressInterval = 100_000_000;

	/** @var resource|null */
	private $connection;

	/** @var array{scheme: string, host: string, user: string, pass: string, port?: int, path?: string} */
	private array $url;
	private bool $passiveMode = true;

	/** @var ?array{string, string} rename that failed, so its outcome is unknown */
	private ?array $pendingRename = null;


	/**
	 * @param  string  $url  ftp://... or ftps://...
	 * @throws \Exception
	 */
	public function __construct(
		#[\SensitiveParameter]
		string $url,
		bool $passiveMode = true,
	) {
		if (!extension_loaded('ftp')) {
			throw new \Exception('PHP extension FTP is not loaded.');
		}
		$url = parse_url($url);
		if (
			!$url
			|| !isset($url['scheme'], $url['user'], $url['pass'], $url['host'])
			|| ($url['scheme'] !== 'ftp' && $url['scheme'] !== 'ftps')
		) {
			throw new \InvalidArgumentException('Invalid URL or missing username, password or host');
		} elseif ($url['scheme'] === 'ftps' && !function_exists('ftp_ssl_connect')) {
			throw new \Exception('PHP extension OpenSSL is not built statically in PHP.');
		}
		$this->url = $url;
		$this->passiveMode = $passiveMode;
	}


	public function __destruct()
	{
		$this->disconnect();
	}


	/**
	 * Connects to FTP server.
	 * @throws ServerException
	 */
	public function connect(): void
	{
		$this->disconnect();
		$this->connection = $this->url['scheme'] === 'ftp'
			? Safe::ftp_connect($this->url['host'], $this->url['port'] ?? 21)
			: Safe::ftp_ssl_connect($this->url['host'], $this->url['port'] ?? 21);

		Safe::ftp_login($this->connection, urldecode($this->url['user']), urldecode($this->url['pass']));

		if ($this->passiveMode) {
			Safe::ftp_set_option($this->connection, FTP_USEPASVADDRESS, false);
			Safe::ftp_pasv($this->connection, $this->passiveMode);
		}

		if (isset($this->url['path'])) {
			Safe::ftp_chdir($this->connection, $this->url['path']);
		}
	}


	/**
	 * Reads remote file from FTP server.
	 * @throws ServerException
	 */
	public function readFile(string $remote, string $local): void
	{
		$this->withReconnect(function () use ($remote, $local) {
			Safe::ftp_get($this->getConnection(), $local, $remote, FTP_BINARY);
		});
	}


	/**
	 * Uploads file to FTP server.
	 * @throws ServerException
	 */
	public function writeFile(string $local, string $remote, ?callable $progress = null): void
	{
		$this->withReconnect(function () use ($local, $remote, $progress) {
			$size = max(filesize($local), 1);
			$handle = Safe::fopen($local, 'rb');
			try {
				$ret = Safe::ftp_nb_fput($this->getConnection(), $remote, $handle, FTP_BINARY);
				$next = $stalled = 0;
				while ($ret === FTP_MOREDATA) {
					if ($progress && hrtime(true) >= $next) {
						$progress(min(ftell($handle) * 100 / $size, 100));
						$next = hrtime(true) + self::ProgressInterval;
					}
					$position = ftell($handle);
					$ret = @ftp_nb_continue($this->getConnection()); // @ a line busy for a second is only a warning
					$stalled = ftell($handle) === $position ? $stalled + 1 : 0;
					if ($ret === FTP_FAILED || $stalled > self::Timeout) {
						throw new ServerException(str_replace('ftp_nb_continue(): ', '', error_get_last()['message'] ?? 'Upload failed.'));
					}
				}
			} catch (\Throwable $e) {
				$this->abortUpload($handle);
				throw $e;
			} finally {
				fclose($handle);
			}
		});

		if ($this->filePermissions) {
			$this->chmod($remote, $this->filePermissions);
		}
		if ($progress) {
			$progress(100);
		}
	}


	/**
	 * Ends an unfinished upload; closing a connection with one over TLS makes PHP crash.
	 * @param  resource  $handle
	 */
	private function abortUpload($handle): void
	{
		$conn = $this->getConnection();
		@ftp_set_option($conn, FTP_TIMEOUT_SEC, 1); // @ the connection may be lost
		fseek($handle, 0, SEEK_END); // there is nothing more to send
		for ($i = 0; $i < 5; $i++) { // a busy line is waited for a second
			if (@ftp_nb_continue($conn) !== FTP_MOREDATA) { // @ the upload may have already failed
				return;
			}
		}
		@ftp_nb_fput($conn, "\n", $handle, FTP_ASCII); // @ an invalid name makes PHP drop the previous upload
	}


	/**
	 * Removes file from FTP server if exists.
	 * @throws ServerException
	 */
	public function removeFile(string $file): void
	{
		$conn = $this->getConnection();
		try {
			Safe::ftp_delete($conn, $file);
		} catch (ServerException $e) {
			// the size is -1 also when the connection is lost, but then there is no reply to NOOP either
			if (Safe::ftp_size($conn, $file) !== -1 || !Safe::ftp_raw($conn, 'NOOP')) {
				throw $e;
			}
		}
	}


	/**
	 * Renames and rewrites file on FTP server.
	 * @throws ServerException
	 */
	public function renameFile(string $old, string $new): void
	{
		// a retry after a lost reply to RNTO would delete the renamed file and then fail on the missing $old
		if ($this->pendingRename === [$old, $new] && $this->isRenamed($old, $new)) {
			$this->pendingRename = null;
			return;
		}
		try {
			Safe::ftp_delete($this->getConnection(), $new);
		} catch (ServerException) {
			// it may not exist; when the refusal matters, the rename fails too
		}
		$this->pendingRename = [$old, $new];
		Safe::ftp_rename($this->getConnection(), $old, $new); // TODO: zachovat permissions
		$this->pendingRename = null;
	}


	/**
	 * Checks whether a rename whose reply was lost took place: $old is gone and $new is a file.
	 * @throws ServerException
	 */
	private function isRenamed(string $old, string $new): bool
	{
		$conn = $this->getConnection();
		return Safe::ftp_size($conn, $old) === -1 && Safe::ftp_size($conn, $new) !== -1;
	}


	/**
	 * Creates directories on FTP server.
	 * @throws ServerException
	 */
	public function createDir(string $dir): void
	{
		if (trim($dir, '/') === '' || $this->isDir($dir)) {
			return;
		}

		$parts = explode('/', $dir);
		$path = '';
		while (!empty($parts)) {
			$path .= array_shift($parts);
			try {
				if ($path !== '') {
					Safe::ftp_mkdir($this->getConnection(), $path);
					if ($this->dirPermissions) {
						$this->chmod($path, $this->dirPermissions);
					}
				}
			} catch (ServerException) {
				if (!$this->isDir($path)) {
					throw new ServerException("Cannot create directory '$path'.");
				}
			}
			$path .= '/';
		}
	}


	/**
	 * Checks if directory exists.
	 * @throws ServerException
	 */
	private function isDir(string $dir): bool
	{
		$conn = $this->getConnection();
		$current = $this->getDir();
		try {
			Safe::ftp_chdir($conn, $dir);
			$res = true;
		} catch (ServerException) {
			$res = false;
		}
		Safe::ftp_chdir($conn, $current ?: '/');
		return $res;
	}


	/**
	 * Removes directory from FTP server if exists.
	 * @throws ServerException
	 */
	public function removeDir(string $dir): void
	{
		try {
			Safe::ftp_rmdir($this->getConnection(), $dir);
		} catch (ServerException $e) {
			if ($this->isDir($dir)) {
				throw $e;
			}
		}
	}


	/**
	 * Recursive deletes content of directory or file.
	 * @throws ServerException
	 */
	public function purge(string $path, ?callable $progress = null): void
	{
		if (!$this->isDir($path)) {
			return;
		}

		$conn = $this->getConnection();
		$dirs = [];
		foreach ((array) Safe::ftp_nlist($conn, $path) as $entry) {
			if ($entry === '' || $entry === $path || preg_match('#(^|/)\.+$#', $entry)) {
				continue;
			} elseif (!str_contains($entry, '/')) {
				$entry = "$path/$entry";
			}

			if ($this->isDir($entry)) {
				$dirs[] = $tmp = "$path/.delete" . uniqid() . count($dirs);
				Safe::ftp_rename($conn, $entry, $tmp);
			} else {
				$this->removeFile($entry);
			}

			if ($progress) {
				$progress($entry);
			}
		}

		foreach ($dirs as $subdir) {
			$this->purge($subdir, $progress);
			Safe::ftp_rmdir($conn, $subdir);
		}
	}


	/**
	 * Returns current directory.
	 * @throws ServerException
	 */
	public function getDir(): string
	{
		return rtrim(Safe::ftp_pwd($this->getConnection()), '/');
	}


	/**
	 * Executes a command on a remote server.
	 * @throws ServerException
	 */
	public function execute(string $command): string
	{
		Safe::ftp_exec($this->getConnection(), $command);
		return '';
	}


	/**
	 * @throws ServerException
	 */
	public function chmod(string $path, int $permissions): void
	{
		try {
			Safe::ftp_chmod($this->getConnection(), $permissions, $path);
		} catch (ServerException) {
			$mode = str_pad(decoct($permissions), 4, '0', STR_PAD_LEFT);
			Safe::ftp_site($this->getConnection(), "CHMOD $mode $path");
		}
	}


	/**
	 * For FTPS, retries the operation once with a fresh connection.
	 * FTPS data connections are prone to intermittent SSL errors.
	 * @param  callable(): void  $operation
	 */
	private function withReconnect(callable $operation): void
	{
		try {
			$operation();
		} catch (ServerException $e) {
			if ($this->url['scheme'] !== 'ftps') {
				throw $e;
			}
			$this->connect();
			$operation();
		}
	}


	/**
	 * Closes the connection, ignoring errors of one the server has already dropped.
	 */
	private function disconnect(): void
	{
		if (!$this->connection) {
			return;
		}
		try {
			// QUIT waits for a reply that never comes when a transfer was interrupted mid-stream
			Safe::ftp_set_option($this->connection, FTP_TIMEOUT_SEC, 1);
		} catch (\Throwable) {
		}
		try {
			// a warning becomes an exception only after ftp_close() returns, so the connection is closed anyway
			Safe::ftp_close($this->connection);
		} catch (\Throwable) {
		}
		$this->connection = null;
	}


	private function getConnection(): mixed
	{
		return $this->connection ?? throw new ServerException('Not connected. Call connect() first.');
	}
}
