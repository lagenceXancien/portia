import { describe, expect, it } from 'vitest';
import { adapterBrand, groupAdaptersByBrand } from '../../resources/assets/js/app/model-picker.js';

/** La marque vient du fabricant que nomme le registre ; la famille ne sert plus que de repli. */
const adapter = (key, family, provider) => ({
    model: { key, name: key, attributes: {}, config: { product: { family } }, ...(provider ? { provider: { name: provider } } : {}) },
});

describe('la marque d’un modèle', () => {
    it('raccourcit le nom du fabricant', () => {
        expect(adapterBrand(adapter('kling/v4', 'Kling 4.0', 'Kuaishou AI Team'))).toBe('Kuaishou');
        expect(adapterBrand(adapter('luma/ray', 'Ray 3.2', 'Luma AI'))).toBe('Luma');
        expect(adapterBrand(adapter('fal-ai/pika/v2.2', 'Pika 2.2', 'Pika Labs'))).toBe('Pika');
    });

    it('garde tel quel un fabricant déjà court', () => {
        expect(adapterBrand(adapter('bytedance/seedance-2.0', 'Seedance 2.0', 'ByteDance'))).toBe('ByteDance');
        expect(adapterBrand(adapter('sd-ultra', '', 'Stability AI'))).toBe('Stability AI');
    });

    it('réunit sous un même fabricant ses familles', () => {
        const groups = groupAdaptersByBrand([
            adapter('seedream', 'Seedream 5', 'ByteDance'),
            adapter('seedance', 'Seedance 2.0', 'ByteDance'),
        ]);
        expect(groups.map(g => g.label)).toEqual(['ByteDance']);
    });

    it('retombe sur la famille sans fabricant', () => {
        expect(adapterBrand(adapter('fal-ai/flux-pro', 'FLUX.1 [pro]'))).toBe('FLUX');
        expect(adapterBrand(adapter('fal-ai/nano-banana-pro', 'Nano Banana Pro'))).toBe('Google');
    });

    it('ignore un fabricant qui n’est pas une marque', () => {
        expect(adapterBrand(adapter('fal-ai/imageutils/rembg', 'Background Remover', 'Image Tools'))).toBe('Background Remover');
    });
});
