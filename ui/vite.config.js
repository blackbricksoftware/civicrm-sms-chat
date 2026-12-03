import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

// Builds ../dist/smschat.js as a single IIFE. CiviCRM's AJAX tab loader
// (CRM_Core_Page::addAjaxResources) skips 'esm' resources, so a module build
// would never run inside the contact tab. Custom-element mode compiles every
// SFC's <style> into the bundle, which injects it into the shadow root; no CSS
// file is emitted.
//
// The output keeps UTF-8 text and the literal ts('...') calls from
// src/strings.js: CRM_SmsChat_Page_Chat scans the bundle for them to send
// their translations to the page.
export default defineConfig({
  plugins: [vue({ customElement: true })],
  define: { 'process.env.NODE_ENV': JSON.stringify('production') },
  build: {
    outDir: '../dist',
    emptyOutDir: true,
    minify: true,
    sourcemap: false,
    lib: {
      entry: 'src/main.js',
      name: 'SmsChat',
      formats: ['iife'],
      fileName: () => 'smschat.js',
    },
  },
});
