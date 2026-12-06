/// <reference types='vitest' />
import { defineConfig } from 'vite';
import angular from '@analogjs/vite-plugin-angular';
import { nxViteTsPaths } from '@nx/vite/plugins/nx-tsconfig-paths.plugin';

export default defineConfig({
  root: __dirname,
  cacheDir: '../../node_modules/.vite/apps/tenant-admin',
  plugins: [angular(), nxViteTsPaths()],
  server: {
    port: 4200,
    host: '0.0.0.0',
    // .mall.local autoriza cualquier profundidad: {subdominio}.{tienda}.{comunidad}.mall.local
    allowedHosts: [
      'localhost',
      '127.0.0.1',
      '.mall.local',
      '.local',
    ],
    proxy: {
      '/api': {
        target: 'http://saas_nginx:80',
        changeOrigin: true,
        secure: false,
      },
      '/storage': {
        target: 'http://saas_nginx:80',
        changeOrigin: true,
        secure: false,
      },
    },
  },
  test: {
    globals: true,
    environment: 'jsdom',
    setupFiles: ['src/test-setup.ts'],
    include: ['src/**/*.spec.ts'],
    reporters: ['default'],
  },
});