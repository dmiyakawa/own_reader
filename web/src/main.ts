import { createApp } from 'vue'
import App from './App.vue'
import './style.css'

// 名前が rss だったころの、端末ごとの設定を引き継ぐ
try {
  for (const k of ['listWidth', 'collapsed']) {
    const old = localStorage.getItem(`rss.${k}`)
    if (old === null) continue
    if (localStorage.getItem(`own_reader.${k}`) === null) localStorage.setItem(`own_reader.${k}`, old)
    localStorage.removeItem(`rss.${k}`)
  }
} catch {
  // 読めなくても既定の値で動く
}

createApp(App).mount('#app')
