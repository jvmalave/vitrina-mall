/// <reference types='vitest' />
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { defineConfig, Plugin } from 'vite';
import angular from '@analogjs/vite-plugin-angular';
import { nxViteTsPaths } from '@nx/vite/plugins/nx-tsconfig-paths.plugin';

function angularServiceWorkerBuildPlugin(): Plugin {
  let outDir = '';
  let shouldGenerateSw = false;

  return {
    name: 'vitrina-angular-service-worker-postbuild',
    apply: 'build',
    configResolved(config) {
      shouldGenerateSw = config.command === 'build' && !process.env['VITEST'];
      outDir = path.resolve(config.root, config.build.outDir);
    },
    closeBundle() {
      if (!shouldGenerateSw || !outDir || !fs.existsSync(outDir)) {
        return;
      }

      const swPackageDir = path.resolve(__dirname, '../../node_modules/@angular/service-worker');
      const ngswWorkerSrc = path.join(swPackageDir, 'ngsw-worker.js');
      const safetyWorkerSrc = path.join(swPackageDir, 'safety-worker.js');
      const ngswConfigCli = path.join(swPackageDir, 'ngsw-config.js');
      const ngswConfigFile = path.resolve(__dirname, 'ngsw-config.json');

      if (!fs.existsSync(ngswWorkerSrc) || !fs.existsSync(ngswConfigCli) || !fs.existsSync(ngswConfigFile)) {
        console.warn('[PWA] Faltan artefactos de @angular/service-worker; se omite generación de ngsw.json.');
        return;
      }

      fs.copyFileSync(ngswWorkerSrc, path.join(outDir, 'ngsw-worker.js'));
      if (fs.existsSync(safetyWorkerSrc)) {
        fs.copyFileSync(safetyWorkerSrc, path.join(outDir, 'safety-worker.js'));
      }

      const frontendRoot = path.resolve(__dirname, '../..');
      const relOutDir = path.relative(frontendRoot, outDir);
      const relConfigFile = path.relative(frontendRoot, ngswConfigFile);

      execFileSync(process.execPath, [ngswConfigCli, relOutDir, relConfigFile, '/'], {
        cwd: frontendRoot,
        stdio: 'inherit',
      });
    },
  };
}

export default defineConfig({
  root: __dirname,
  cacheDir: '../../node_modules/.vite/apps/tenant-admin',
  plugins: [angular(), nxViteTsPaths(), angularServiceWorkerBuildPlugin()],
  build: {
    emptyOutDir: true,
  },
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
    // Procesos hijos aislados por archivo: evita SIGSEGV de worker_threads bajo Node 22 con Sass/jsdom
    pool: 'forks',
    environment: 'jsdom',
    setupFiles: ['src/test-setup.ts'],
    include: ['src/**/*.spec.ts'],
    reporters: ['default'],
  },
});
