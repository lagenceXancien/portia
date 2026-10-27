<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/**
 * The screen « Associate the folder tree » (AX Brain and SharePoint, lot
 * 3), end to end: read the folders of a followed library, apply the
 * owner's choice, and run the importer, as a preview or for real. The
 * tree is read again at each run: what SharePoint gained since the
 * preview shows up, and the choice is kept by folder id.
 */
final class SharePointTreeAssociation
{
    public function __construct(
        private SharePointTreeTargets $targets,
        private SharePointTreeReader $reader,
        private TreeChoiceApplier $applier,
        private WorkFolderTreeImporter $importer,
        private SharePointTreeGateways $gateways,
    ) {
    }

    /** @throws TreeImportRefusedException */
    public function tree(TreeRequest $request): SharePointFolderTree
    {
        $target = $this->targets->open($request->drive, $request->workspace, $request->operator);

        return $this->reader->read($target, $request->depth);
    }

    /** @throws TreeImportRefusedException */
    public function run(TreeRequest $request, TreeChoice $choice, TreeImportMode $mode): TreeImportReport
    {
        $target = $this->targets->open($request->drive, $request->workspace, $request->operator);
        $tree = $this->applier->apply($this->reader->read($target, $request->depth), $choice);
        $gateway = $this->gateways->open($target, $request->operator);

        $context = new TreeImportContext($tree, $request->workspace, $request->operator, $gateway);

        return $this->importer->run($context, $mode);
    }
}
