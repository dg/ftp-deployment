<?php declare(strict_types=1);

use Deployment\{CliRunner, InterruptHandler, Logger, Preprocessor};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function createPreprocessor(string $ini): Preprocessor
{
	file_put_contents($file = TEMP_DIR . '/deployment.ini', $ini);
	$deployer = (function () use ($file) {
		$this->configFile = $file;
		$this->console = new Nette\CommandLine\Console;
		$this->logger = new Logger(TEMP_DIR . '/cli.log');
		$this->logger->showProgress = false;
		$this->interruptHandler = new InterruptHandler;
		$this->mode = null;
		$this->loadConfig(null, noProgress: true);
		return $this->createDeployer(reset($this->batches));
	})->call(new CliRunner);

	$filter = (fn() => $this->filters['js'][0]['filter'])->call($deployer);
	return (new ReflectionFunction($filter))->getClosureThis();
}


test('the mark is required by default', function () {
	$preprocessor = createPreprocessor("remote = file:///remote\npreprocess = yes\n");
	Assert::true($preprocessor->requireCompressMark);
});


test('the option is read regardless of its case', function () {
	$preprocessor = createPreprocessor("remote = file:///remote\npreprocess = yes\nrequireCompressMark = no\n");
	Assert::false($preprocessor->requireCompressMark);
});
