import { defineConfig, loadEnv } from 'vite';
import tailwindcss from "@tailwindcss/vite";
import react from '@vitejs/plugin-react';
import fs from 'fs';
import FullReload from 'vite-plugin-full-reload';

let input = {
    base: './resources/assets/js/base/index.js',
    app: './resources/assets/js/app/index.js',
    auth: './resources/assets/js/auth/index.js',
    admin: './resources/assets/js/admin/index.js',
    visualStudioShared: './resources/assets/js/visual-studio-shared.jsx',
    clientPresentationPublic: './resources/assets/js/client-presentation-public.js',
    style: './resources/assets/css/index.css',
    icons: './resources/assets/css/icons.css',
    visualStudioSharedStyle: './resources/assets/css/visual-studio-shared.css',
};

if (fs.existsSync('./resources/assets/js/install/index.js')) {
    input.install = './resources/assets/js/install/index.js';
}

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const devServerHost = env.VITE_DEV_SERVER_HOST || '127.0.0.1';
    const devServerPort = Number(env.VITE_DEV_SERVER_PORT || '5173');

    return {
        root: './', // Source files directory
        base: '/', // Base public path for assets
        publicDir: 'resources/static',
        build: {
            manifest: true,
            outDir: 'public', // Where Vite outputs the built assets
            assetsDir: 'assets', // The directory where Vite places the generated assets
            emptyOutDir: false, // Clean the output directory before each build
            rollupOptions: {
                input: input,
            },
        },
        optimizeDeps: {
            include: [
                'alpinejs',
                'react',
                'react-dom/client',
                '@xyflow/react',
                '@alpinejs/mask',
                '@alpinejs/sort',
                '@ryangjchandler/alpine-tooltip',
                'apexcharts',
                'card-validator',
                'eventsource-parser',
                'fast-blurhash',
                'filesize',
                'highlight.js',
                'jwt-decode',
                'remarkable',
                'restricted-input',
                'wavesurfer.js',
                'katex',
                'libphonenumber-js',
                'morphdom',
                '@editorjs/editorjs',
                '@editorjs/header',
                '@editorjs/list',
                '@editorjs/checklist',
                '@editorjs/quote',
                '@editorjs/code',
                '@editorjs/table',
                '@editorjs/underline',
                '@editorjs/inline-code',
                '@editorjs/marker',
            ], // Explicitly include required dependencies
        },
        server: {
            host: devServerHost,
            cors: true,
            strictPort: true,
            port: devServerPort,
            hmr: {
                host: devServerHost,
                clientPort: devServerPort,
                overlay: true,
            }
        },
        css: {
            devSourcemap: true,
        },
        plugins: [
            react(),
            tailwindcss(),
            FullReload([
                './resources/**/*.twig',
                // './resources/**/*.css',
            ])
        ]
    };
});
