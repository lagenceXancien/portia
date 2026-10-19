<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

use Generator;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

#[WorkflowInterface]
interface SharePointImportWorkflowInterface
{
    #[WorkflowMethod(name: 'Avatawork.SharePoint.ImportV1')]
    public function run(SharePointImportWorkflowInput $input): Generator;
}
