import fs from 'node:fs';
import path from 'node:path';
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

    it('raccourcit Google DeepMind comme les autres fabricants longs', () => {
        // « Lyria » n'est pas dans la table des familles : seul le fabricant donne « Google ».
        expect(adapterBrand(adapter('google/lyria-3', 'Lyria 3', 'Google DeepMind'))).toBe('Google');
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

    it('le fabricant prime sur la famille, qui ne sert que de repli', () => {
        expect(adapterBrand(adapter('fal-ai/flux-pro', 'FLUX.1 [pro]', 'Black Forest Labs'))).toBe('Black Forest Labs');
        expect(adapterBrand(adapter('fal-ai/flux-pro', 'FLUX.1 [pro]'))).toBe('FLUX');
        expect(adapterBrand(adapter('fal-ai/nano-banana-pro', 'Nano Banana Pro'))).toBe('Google');
    });
});

/*
 * Les cas ci-dessus sont des cartes faites main : ils passent encore si le
 * registre perd un bloc `provider` ou une version. Ceux-ci lisent le vrai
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
const familyOf = adapterCard => String(adapterCard.model.config?.product?.family || '');
const brandGroup = label => groupAdaptersByBrand(realAdapters()).find(group => group.label === label);

describe('la marque sur le vrai registre', () => {
    it('chaque modèle image et vidéo nomme son fabricant, et sa marque en sort', () => {
        const missing = mediaModels
            .filter(({ model }) => !String(model.provider?.name || '').trim())
            .map(({ model }) => model.key);
        expect(missing).toEqual([]);

        // Hors « Image Tools », la marque affichée est le fabricant (au libellé court près),
        // jamais une famille ni « Other providers ».
        const short = { 'Kuaishou AI Team': 'Kuaishou', 'Luma AI': 'Luma', 'Pika Labs': 'Pika' };
        const wrong = realAdapters()
            .filter(card => card.model.provider?.name !== 'Image Tools')
            .filter(card => adapterBrand(card) !== (short[card.model.provider.name] || card.model.provider.name))
            .map(card => `${card.key} → ${adapterBrand(card)}`);
        expect(wrong).toEqual([]);
    });

    it('range Kling sous Kuaishou', () => {
        const kling = realAdapters().filter(card => /kling/.test(card.key) || familyOf(card).startsWith('Kling'));
        expect(kling.length).toBeGreaterThan(10);
        expect([...new Set(kling.map(adapterBrand))]).toEqual(['Kuaishou']);
        expect(brandGroup('Kling')).toBeUndefined();
    });

    it('réunit Seedream et Seedance sous ByteDance', () => {
        const bytedance = brandGroup('ByteDance');
        expect(bytedance).toBeDefined();
        // Par la clé : des cartes Seedance n'ont pas (encore) de fiche produit, donc pas de famille.
        const seed = realAdapters().filter(card => /seed(ream|ance)/.test(card.key));
        expect(seed.some(card => familyOf(card).startsWith('Seedream'))).toBe(true);
        expect(seed.some(card => familyOf(card).startsWith('Seedance'))).toBe(true);
        // Toutes, pas seulement quelques-unes : un « Bytedance » mal écrit ferait un second groupe.
        const inGroup = new Set(bytedance.adapters.map(card => card.key));
        const offered = seed.filter(card => !card.model.attributes?.deprecated);
        expect(offered.filter(card => !inGroup.has(card.key)).map(card => card.key)).toEqual([]);
        expect(brandGroup('Seedream')).toBeUndefined();
        expect(brandGroup('Seedance')).toBeUndefined();
    });

    it('range FLUX sous Black Forest Labs', () => {
        const flux = realAdapters().filter(card => /flux/.test(card.key) || familyOf(card).startsWith('FLUX'));
        expect(flux.length).toBeGreaterThan(5);
        expect([...new Set(flux.map(adapterBrand))]).toEqual(['Black Forest Labs']);
        expect(brandGroup('FLUX')).toBeUndefined();
    });

    it('réunit un fabricant servi en direct et via fal.ai', () => {
        expect(adapterBrand(realAdapter('luma/photon-1'))).toBe('Luma');
        expect(adapterBrand(realAdapter('gpt-image-2'))).toBe('OpenAI');
        expect(adapterBrand(realAdapter('grok-imagine-video-1.5'))).toBe('xAI');
        expect(adapterBrand(realAdapter('sd-ultra'))).toBe('Stability AI');
        expect(adapterBrand(realAdapter('clipdrop'))).toBe('ClipDrop');

        const groups = groupAdaptersByBrand(realAdapters());
        const labels = groups.map(group => group.label);
        expect(new Set(labels).size).toBe(labels.length);
        // Un même fabricant écrit de deux façons (« ByteDance », « Bytedance ») ferait deux groupes.
        const folded = labels.map(label => label.toLowerCase().replace(/\s+/g, ''));
        expect(folded.filter((label, index) => folded.indexOf(label) !== index)).toEqual([]);
        expect(labels).not.toContain('Image Tools');
        expect(labels).not.toContain('Kuaishou AI Team');
        expect(labels).not.toContain('Luma AI');
        expect(labels).not.toContain('Other providers');

        const luma = brandGroup('Luma');
        expect([...new Set(luma.adapters.map(a => serviceOf(a.key)))].sort()).toEqual(['falai', 'luma']);

        const openai = brandGroup('OpenAI');
        expect([...new Set(openai.adapters.map(a => serviceOf(a.key)))].sort()).toEqual(['falai', 'openai']);
    });

    it('les outils d’image gardent leur famille quand les vrais fabricants priment', () => {
        expect(realAdapter('fal-ai/imageutils/rembg').model.provider?.name).toBe('Image Tools');
        expect(adapterBrand(realAdapter('fal-ai/imageutils/rembg'))).toBe('Background Remover');
        expect(adapterBrand(realAdapter('kling/v4'))).toBe('Kuaishou');
    });
});

describe('version et mois de sortie dans le vrai registre', () => {
    const products = mediaModels
        .map(({ model }) => ({ key: model.key, product: model.config?.product }))
        .filter(entry => entry.product);

    it('au moins 82 modèles nomment leur version, 63 leur mois de sortie, tous bien formés', () => {
        expect(products.filter(({ product }) => product.version).length).toBeGreaterThanOrEqual(82);
        expect(products.filter(({ product }) => product.released).length).toBeGreaterThanOrEqual(63);

        const bad = products.filter(({ product }) =>
            ('version' in product && (typeof product.version !== 'string' || !product.version.trim()))
            || ('released' in product && !/^\d{4}-(0[1-9]|1[0-2])$/.test(String(product.released))));
        expect(bad.map(entry => entry.key)).toEqual([]);
    });

    it('Nano Banana 2 et 2.1 ont leur fiche produit', () => {
        for (const key of ['fal-ai/nano-banana-2', 'google/nano-banana-2.1']) {
            const product = realAdapter(key).model.config?.product;
            expect(product?.family, key).toBeTruthy();
            expect(product?.version, key).toBeTruthy();
            expect(product?.studios, key).toContain('image');
            expect(product?.workflows, key).toContain('image.create');
        }
    });
});
