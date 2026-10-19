<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

#[ActivityInterface(prefix: 'Avatawork.SharePoint.ImportV1.')]
interface SharePointImportActivityInterface
{
    #[ActivityMethod]
    public function process(SharePointImportWorkflowInput $input): SharePointImportWorkflowResult;
}
