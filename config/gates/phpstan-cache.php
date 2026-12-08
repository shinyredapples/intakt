<?php

declare(strict_types=1);

use Intakt\Gates\GatesCache;

return ['parameters' => ['tmpDir' => GatesCache::folderNamedAfterCode('phpstan', __DIR__.'/src/PhpStan')]];
