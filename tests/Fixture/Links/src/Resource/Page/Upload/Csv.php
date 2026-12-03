<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page\Upload;

use Acme\Links\Support\AbstractUpload;

class Csv extends AbstractUpload
{
    protected function title(): string
    {
        return 'CSV';
    }
}
