<?php

// The suite starts hundreds of runs. The tests of the printed result start PHP processes of their own.

require __DIR__ . '/../vendor/autoload.php';

VoltTest\Result\ResultPrinter::$muted = true;
