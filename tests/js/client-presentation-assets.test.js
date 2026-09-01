import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('client presentation folder assets', () => {
  let editorSource;
  let publicSource;

  beforeAll(async () => {
    [editorSource, publicSource] = await Promise.all([
      readFile(path.join(repositoryRoot, 'resources/assets/js/app/client-presentation.js'), 'utf8'),
      readFile(path.join(repositoryRoot, 'resources/assets/js/client-presentation-public.js'), 'utf8'),
    ]);
  });

  it('turns every native_text asset into editable Editor.js blocks', () => {
    expect(editorSource).toContain("assetPresentationMode(asset) !== 'native_text'");
    expect(editorSource).toContain('nativeBlocksForAsset(asset)');
    expect(editorSource).toContain('expandNativeAssetBlock(block)');
    expect(editorSource).toContain("'artifact',");
    expect(editorSource).not.toContain('.slice(0, 6000)');
    expect(editorSource).not.toContain('return blocks.slice(0, 40)');
  });

  it('keeps contacts and unknown linked types available as attachments', () => {
    expect(editorSource).toContain('const presentableAssets = this.assets;');
    expect(editorSource).toContain("presentation_mode: assetPresentationMode(asset)");
    expect(editorSource).toContain("this.data.presentation_mode === 'attachment'");
  });

  it('renders attachment blocks in the public presentation too', () => {
    expect(publicSource).toContain("mode === 'attachment'");
    expect(publicSource).toContain('data.download_url');
    expect(publicSource).toContain('avata-presentation-asset--${safeClass(mode)}');
  });
});
