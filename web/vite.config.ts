import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
  plugins: [vue()],
  // /restricted/own_reader/ など、どこに置いても動くよう相対パスにする
  base: './',
  build: { target: 'es2022' },
  server: {
    // 開発時は OWN_READER_DATA_DIR=... OWN_READER_DEV_USER=... php -S 127.0.0.1:8080 -t ../api ../scripts/dev-router.php で API を動かしておく
    proxy: { '/api.php': 'http://127.0.0.1:8080' },
  },
  test: { include: ['src/**/*.test.ts'] },
})
