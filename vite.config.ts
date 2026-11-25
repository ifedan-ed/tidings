/**
 * Builds the two entry points Nextcloud loads (js/tidings-main.mjs and
 * js/tidings-admin.mjs) as ES modules. The composer is split into its own
 * chunk and loaded on first use. All CSS goes into css/tidings-main.css,
 * which the page links with Util::addStyle, so no chunk has to inject
 * styles at run time.
 */
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig(({ mode }) => ({
	plugins: [vue()],
	base: './',
	build: {
		outDir: '.',
		emptyOutDir: false,
		sourcemap: mode === 'development',
		cssCodeSplit: false,
		modulePreload: false,
		target: 'es2022',
		rollupOptions: {
			input: {
				'tidings-main': 'src/main.ts',
				'tidings-admin': 'src/admin.ts',
			},
			output: {
				entryFileNames: 'js/[name].mjs',
				chunkFileNames: 'js/chunks/[name]-[hash].mjs',
				assetFileNames: (info) => (info.names?.some((n) => n.endsWith('.css')) ? 'css/tidings-main.css' : 'img/build/[name]-[hash][extname]'),
			},
		},
	},
	test: {
		environment: 'jsdom',
		include: ['tests/js/**/*.test.ts'],
	},
}))
