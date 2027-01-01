<?php declare(strict_types=1);

/**
 * FTP Deployment
 *
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Deployment;


/**
 * Builds a Server instance (wrapped in RetryServer) from a configuration array.
 */
class ServerFactory
{
	public function __construct(
		private readonly Logger $logger,
		private readonly InterruptHandler $interruptHandler,
	) {
	}


	/**
	 * @param  array<string, mixed>  $config
	 * @throws \Exception
	 */
	public function create(array $config): Server
	{
		if (
			empty($config['remote'])
			|| !($urlParts = parse_url($config['remote']))
			|| !isset($urlParts['scheme'])
		) {
			throw new \Exception("Missing or invalid 'remote' URL in config.");
		}
		if (isset($config['user'])) {
			$urlParts['user'] = urlencode($config['user']);
		}
		if (isset($config['password'])) {
			$urlParts['pass'] = urlencode($config['password']);
		}

		if ($urlParts['scheme'] === 'ftp') {
			$this->logger->log('Note: connection is not encrypted', 'white/red');
		}

		$server = match ($urlParts['scheme']) {
			'phpsec' => new PhpsecServer(
				Helpers::buildUrl($urlParts),
				$config['publickey'] ?? null,
				$config['privatekey'] ?? null,
				$config['passphrase'] ?? null,
				$config['hostkey'] ?? null,
			),
			'sftp' => new SshServer(
				Helpers::buildUrl($urlParts),
				$config['publickey'] ?? null,
				$config['privatekey'] ?? null,
				$config['passphrase'] ?? null,
				$config['hostkey'] ?? null,
			),
			'file' => new FileServer($config['remote']),
			'ftps' => match (true) {
				extension_loaded('curl') && ($config['curl'] ?? true) => new CurlServer(
					Helpers::buildUrl($urlParts),
					(bool) $config['passivemode'],
					!empty($config['verifycertificate']),
				),
				!empty($config['verifycertificate']) => throw new \Exception("Option 'verifyCertificate' requires the cURL extension."),
				default => new FtpServer(Helpers::buildUrl($urlParts), (bool) $config['passivemode']),
			},
			default => new FtpServer(Helpers::buildUrl($urlParts), (bool) $config['passivemode']),
		};
		// only where 'curl = no' is a way out
		if ($server instanceof CurlServer && empty($config['verifycertificate']) && extension_loaded('ftp')) {
			$server->onConnectionNotReused = fn() => $this->logger->log(
				'Warning: libcurl ' . (curl_version()['version'] ?? '') . ' does not reuse the FTPS connection,'
				. " which slows down the deployment; set 'curl = no' in the config to deploy faster.",
				'red',
			);
		}
		$server->filePermissions = empty($config['filepermissions'])
			? null
			: (int) octdec($config['filepermissions']);
		$server->dirPermissions = empty($config['dirpermissions'])
			? null
			: (int) octdec($config['dirpermissions']);
		$server->allowChmod = (bool) ($config['allowchmod'] ?? true);
		if (!$server->allowChmod && ($server->filePermissions || $server->dirPermissions)) {
			throw new \Exception("Options 'filePermissions' and 'dirPermissions' cannot be used with 'allowChmod = no'.");
		}

		return new RetryServer($server, $this->logger, $this->interruptHandler);
	}
}
