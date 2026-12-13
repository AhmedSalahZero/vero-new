import { onMounted, onUnmounted } from 'vue'

// The Back button can show the page as it was before the last save, and saving it again wrote the old values over the
// new ones. Such a page loads again.
export function useReloadOnBack() {
  const reloadWhenRestored = (event) => {
    if (event.persisted) {
      window.location.reload()
    }
  }

  onMounted(() => window.addEventListener('pageshow', reloadWhenRestored))
  onUnmounted(() => window.removeEventListener('pageshow', reloadWhenRestored))
}
