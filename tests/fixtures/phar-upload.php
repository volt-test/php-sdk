<?php

// Puts a scenario class and the file it uploads in a new archive, and starts it with run() and
// cloud(), without an engine. With 'class' or 'inline', the class in the archive is a SharedSteps,
// included by a scenario class on disk or by an inline scenario.
// Usage: php -d phar.readonly=0 phar-upload.php <autoload.php> <new archive, *.phar> [class|inline]
// Prints {"folder", "file_exists", "run", "cloud"}: the folder of the class, whether PHP finds the
// file in it, and what each call threw, or null.

use Tests\Scenarios\ClosureScenario;
use Tests\Scenarios\UploadScenario;
use Tests\Support\TestableProcessManager;
use VoltTest\Scenario;
use VoltTest\SharedSteps;
use VoltTest\Steps;
use VoltTest\VoltTest;

$argv = is_array($_SERVER['argv'] ?? null) ? array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv']) : [];
[, $autoload, $archive, $includedBy] = $argv + ['', '', '', ''];
require $autoload;

$phar = new Phar($archive);
$phar->addFromString('tests/avatar.txt', 'x');
$phar->addFromString('tests/scenario.php', sprintf(
    '<?php return new class () extends \%s { public function configure(\VoltTest\ScenarioConfig $c): void { $c->name("Up"); } };',
    UploadScenario::class
));
$phar->addFromString('tests/shared.php', '<?php return new class () implements \VoltTest\SharedSteps {
    public function steps(\VoltTest\Steps $s): void { $s->step("Send")->post("/multipart")->multipart(files: ["doc" => "avatar.txt"]); }
};');
$object = require 'phar://' . $archive . ($includedBy === '' ? '/tests/scenario.php' : '/tests/shared.php');
if (! $object instanceof Scenario && ! $object instanceof SharedSteps) {
    exit(3);
}
$folder = dirname((string) (new ReflectionObject($object))->getFileName());

$test = VoltTest::create('T')->target('https://shop.example.com');
if ($object instanceof Scenario) {
    $test->scenarios([$object]);
} else {
    $include = static fn (Steps $s) => $s->include($object, prefix: 'Auth');
    $includedBy === 'class' ? $test->scenarios([new ClosureScenario($include, 'Up')]) : $test->scenario('Up')->steps($include);
}
(new ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, new TestableProcessManager());
$threw = [];
foreach (['run' => static fn () => $test->run(), 'cloud' => static fn () => $test->cloud(apiKey: 'vt_test')] as $name => $start) {
    try {
        $start();
        $threw[$name] = null;
    } catch (Throwable $e) {
        $threw[$name] = $e::class . ': ' . $e->getMessage();
    }
}

echo json_encode(['folder' => $folder, 'file_exists' => is_file($folder . '/avatar.txt')] + $threw, JSON_THROW_ON_ERROR), "\n";
