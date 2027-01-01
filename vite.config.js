import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// The React app lives in resources/js and is served by Laravel (resources/views/app.blade.php).
// `npm run build` writes it to public/build; `npm run dev` hot-reloads it inside `php artisan serve`.
export default defineConfig({
  plugins: [
    laravel({
      input: ['resources/js/main.jsx'],
      refresh: true,
    }),
    react(),
    tailwindcss(),
  ],
  server: {
    host: '127.0.0.1', // an IPv6 address like [::1] isn't accepted by the page's security policy
    watch: {
      ignored: ['**/storage/framework/views/**'],
    },
  },
})
