<?php declare(strict_types=1);

use Deployment\{CurlServer, FileServer, FtpServer, InterruptHandler, Logger, RetryServer, Server, ServerFactory};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function createServer(array $config): Server
{
	$factory = new ServerFactory(new Logger(TEMP_DIR . '/factory.log'), new InterruptHandler);
	$server = $factory->create($config + ['passivemode' => true]);
	Assert::type(RetryServer::class, $server);
	return (new ReflectionProperty($server, 'server'))->getValue($server);
}


test('ftps:// goes through cURL when the extension is loaded', function () {
	if (!extension_loaded('curl') || !extension_loaded('ftp')) {
		Tester\Environment::skip('Requires the cURL and FTP extensions.');
	}

	Assert::type(CurlServer::class, createServer(['remote' => 'ftps://user:secret@example.com/dir']));
	Assert::type(FtpServer::class, createServer(['remote' => 'ftps://user:secret@example.com/dir', 'curl' => false]));
});


test('cURL warns when it does not reuse the connection', function () {
	if (!extension_loaded('curl') || !extension_loaded('ftp')) {
		Tester\Environment::skip('Requires the cURL and FTP extensions.');
	}

	$server = createServer(['remote' => 'ftps://user:secret@example.com/dir']);
	Assert::type(Closure::class, $server->onConnectionNotReused);
	($server->onConnectionNotReused)();
	$log = file_get_contents(TEMP_DIR . '/factory.log');
	Assert::contains('does not reuse the FTPS connection', $log);
	Assert::contains("set 'curl = no'", $log);

	// the FTP extension cannot verify the certificate
	$server = createServer(['remote' => 'ftps://user:secret@example.com/dir', 'verifycertificate' => '1']);
	Assert::null($server->onConnectionNotReused);
});


test('cURL verifies the certificate when asked to', function () {
	if (!extension_loaded('curl')) {
		Tester\Environment::skip('Requires the cURL extension.');
	}

	$verifies = fn(array $config): bool => (new ReflectionProperty(CurlServer::class, 'verifyCertificate'))
		->getValue(createServer(['remote' => 'ftps://user:secret@example.com/dir'] + $config));

	Assert::false($verifies([]));
	Assert::true($verifies(['verifycertificate' => '1']));
	Assert::false($verifies(['verifycertificate' => '']));

	Assert::exception(
		fn() => createServer(['remote' => 'ftps://user:secret@example.com/dir', 'curl' => false, 'verifycertificate' => '1']),
		Exception::class,
		"Option 'verifyCertificate' requires the cURL extension.",
	);
});


test('ftp:// stays with the FTP extension', function () {
	if (!extension_loaded('ftp')) {
		Tester\Environment::skip('Requires the FTP extension.');
	}

	Assert::type(FtpServer::class, createServer(['remote' => 'ftp://user:secret@example.com/dir']));
});


test('other protocols', function () {
	Assert::type(FileServer::class, createServer(['remote' => 'file:///srv/www']));
});


test('allowChmod', function () {
	$remote = ['remote' => 'phpsec://user@example.com/dir'];
	Assert::true(createServer($remote)->allowChmod);
	Assert::true(createServer($remote + ['allowchmod' => '1'])->allowChmod);
	Assert::false(createServer($remote + ['allowchmod' => ''])->allowChmod);

	foreach (['filepermissions', 'dirpermissions'] as $option) {
		Assert::exception(
			fn() => createServer($remote + ['allowchmod' => '', $option => '0755']),
			Exception::class,
			"Options 'filePermissions' and 'dirPermissions' cannot be used with 'allowChmod = no'.",
		);
	}
});


test('invalid remote', function () {
	Assert::exception(
		fn() => createServer(['remote' => '']),
		Exception::class,
		"Missing or invalid 'remote' URL in config.",
	);
});
