import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import { adapterBrand, groupAdaptersByBrand } from '../../resources/assets/js/app/model-picker.js';

/** La marque vient de `product.brand` ; la table des familles ne sert plus que de repli. */
const adapter = (key, product) => ({ model: { key, name: key, attributes: {}, config: { product } } });

describe('la marque d’un modèle', () => {
    it('est le fabricant que nomme le registre', () => {
        expect(adapterBrand(adapter('kling/v4', { brand: 'Kuaishou', family: 'Kling 4.0' }))).toBe('Kuaishou');
        expect(adapterBrand(adapter('fal-ai/flux-pro', { brand: 'Black Forest Labs', family: 'FLUX.1 [pro]' }))).toBe('Black Forest Labs');
    });

    it('sans marque, se déduit encore de la famille', () => {
        expect(adapterBrand(adapter('fal-ai/flux-pro', { family: 'FLUX.1 [pro]' }))).toBe('FLUX');
        expect(adapterBrand(adapter('fal-ai/nano-banana-pro', { family: 'Nano Banana Pro' }))).toBe('Google');
        expect(adapterBrand(adapter('fal-ai/lyria3', { brand: '  ', family: 'Lyria 3' }))).toBe('Lyria 3');
    });

    it('réunit sous un même fabricant ses familles', () => {
        const groups = groupAdaptersByBrand([
            adapter('seedream', { brand: 'ByteDance', family: 'Seedream 5' }),
            adapter('seedance', { brand: 'ByteDance', family: 'Seedance 2.0' }),
        ]);
        expect(groups.map(g => g.label)).toEqual(['ByteDance']);
    });
});

/*
 * Les cas ci-dessus sont des cartes faites main. Ceux-ci lisent le vrai
 * catalogue et passent la vraie fonction de regroupement dessus.
 */
const registry = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../config/registry/base.json'), 'utf8'));
const mediaModels = registry.directory
    .flatMap(service => (service.models || []).map(model => ({ service: service.key, model })))
    .filter(({ model }) => ['image', 'video'].includes(model.type));
const serviceOf = key => mediaModels.find(({ model }) => model.key === key)?.service;
const realAdapter = key => {
    const found = mediaModels.find(({ model }) => model.key === key);
    if (!found) {
        throw new Error(`no registry card ${key}`);
    }
    return { key, model: found.model };
};
const realAdapters = () => mediaModels.map(({ model }) => ({ key: model.key, model }));
const brandGroup = label => groupAdaptersByBrand(realAdapters()).find(group => group.label === label);

describe('la marque sur le vrai registre', () => {
    it('range Kling sous Kuaishou', () => {
        const kling = realAdapters().filter(card => /kling/.test(card.key));
        expect(kling.length).toBeGreaterThan(10);
        expect([...new Set(kling.map(adapterBrand))]).toEqual(['Kuaishou']);
        expect(brandGroup('Kling')).toBeUndefined();
    });

    it('réunit Seedream et Seedance sous ByteDance', () => {
        const bytedance = brandGroup('ByteDance');
        expect(bytedance).toBeDefined();
        const seed = realAdapters().filter(card => /seed(ream|ance)/.test(card.key) && !card.model.attributes?.deprecated);
        expect(seed.some(card => /seedream/.test(card.key))).toBe(true);
        expect(seed.some(card => /seedance/.test(card.key))).toBe(true);
        const inGroup = new Set(bytedance.adapters.map(card => card.key));
        expect(seed.filter(card => !inGroup.has(card.key)).map(card => card.key)).toEqual([]);
        expect(brandGroup('Seedream')).toBeUndefined();
        expect(brandGroup('Seedance')).toBeUndefined();
    });

    it('range FLUX sous Black Forest Labs, et Wan sous Alibaba', () => {
        const flux = realAdapters().filter(card => /flux/.test(card.key));
        expect(flux.length).toBeGreaterThan(5);
        expect([...new Set(flux.map(adapterBrand))]).toEqual(['Black Forest Labs']);
        expect(brandGroup('FLUX')).toBeUndefined();

        const wan = realAdapters().filter(card => /wan/.test(card.key));
        expect(wan.length).toBeGreaterThan(2);
        expect([...new Set(wan.map(adapterBrand))]).toEqual(['Alibaba']);
    });

    it('réunit un fabricant servi en direct et via fal.ai, sans doublon de libellé', () => {
        expect(adapterBrand(realAdapter('luma/photon-1'))).toBe('Luma');
        expect(adapterBrand(realAdapter('gpt-image-2'))).toBe('OpenAI');
        expect(adapterBrand(realAdapter('grok-imagine-video-1.5'))).toBe('xAI');
        expect(adapterBrand(realAdapter('sd-ultra'))).toBe('Stability AI');

        const labels = groupAdaptersByBrand(realAdapters()).map(group => group.label);
        // Un même fabricant écrit de deux façons (« ByteDance », « Bytedance ») ferait deux groupes.
        const folded = labels.map(label => label.toLowerCase().replace(/\s+/g, ''));
        expect(folded.filter((label, index) => folded.indexOf(label) !== index)).toEqual([]);
        expect(labels).not.toContain('Other providers');

        expect([...new Set(brandGroup('Luma').adapters.map(a => serviceOf(a.key)))].sort()).toEqual(['falai', 'luma']);
        expect([...new Set(brandGroup('OpenAI').adapters.map(a => serviceOf(a.key)))].sort()).toEqual(['falai', 'openai']);
    });
});

describe('rien ne change encore à l’écran', () => {
    // La fenêtre de choix affiche `provider.name || service` sous chaque modèle,
    // et son icône : la marque va dans `product.brand`, pas dans `provider`.
    it('les modèles servis en direct n’ont toujours pas de bloc provider', () => {
        const direct = mediaModels.filter(({ service }) => service !== 'falai');
        expect(direct.length).toBeGreaterThan(10);
        expect(direct.filter(({ model }) => model.provider).map(({ model }) => model.key)).toEqual([]);
    });
});
