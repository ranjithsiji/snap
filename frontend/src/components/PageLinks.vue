<script setup>
import { computed } from 'vue'

/**
 * Numbered page links: ‹ 1 2 3 … 7 ›. Always the first and last page, the
 * current one and its neighbours, with an ellipsis for each gap, so a long
 * list stays one short row.
 */
const props = defineProps({
  page: { type: Number, required: true },
  pages: { type: Number, required: true },
  label: { type: String, default: 'Pages' },
})

const emit = defineEmits(['update:page'])

const items = computed(() => {
  const { page, pages } = props
  const wanted = new Set([1, pages, page - 1, page, page + 1].filter((n) => n >= 1 && n <= pages))

  // Fill a gap of exactly one page rather than hiding it behind "…".
  const sorted = [...wanted].sort((a, b) => a - b)
  const list = []

  sorted.forEach((n, i) => {
    const previous = sorted[i - 1]

    if (previous !== undefined && n - previous === 2) list.push(previous + 1)
    else if (previous !== undefined && n - previous > 2) list.push('…')

    list.push(n)
  })

  return list
})

function go(n) {
  if (n >= 1 && n <= props.pages && n !== props.page) emit('update:page', n)
}
</script>

<template>
  <nav v-if="pages > 1" class="page-links" :aria-label="label">
    <button
      type="button"
      class="page-link page-link-step"
      :disabled="page === 1"
      aria-label="Previous page"
      @click="go(page - 1)"
    >
      ‹
    </button>

    <template v-for="(item, i) in items" :key="`${item}-${i}`">
      <span v-if="item === '…'" class="page-gap" aria-hidden="true">…</span>
      <button
        v-else
        type="button"
        class="page-link"
        :class="{ 'is-current': item === page }"
        :aria-current="item === page ? 'page' : undefined"
        :aria-label="`Page ${item}`"
        @click="go(item)"
      >
        {{ item }}
      </button>
    </template>

    <button
      type="button"
      class="page-link page-link-step"
      :disabled="page === pages"
      aria-label="Next page"
      @click="go(page + 1)"
    >
      ›
    </button>
  </nav>
</template>

<style scoped>
.page-links {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-25);
}

.page-link {
  min-width: 2.25rem;
  height: 2.25rem;
  padding: 0 var(--spacing-50);
  border: 1px solid var(--border-color-base);
  border-radius: 8px;
  background-color: var(--background-color-base);
  color: var(--color-base);
  font: inherit;
  font-weight: var(--font-weight-bold);
  cursor: pointer;
}

.page-link:hover:not(:disabled):not(.is-current) {
  border-color: var(--border-color-progressive);
  color: var(--color-progressive);
}

.page-link:focus-visible {
  outline: 2px solid var(--border-color-progressive);
  outline-offset: 2px;
}

.page-link.is-current {
  border-color: var(--background-color-progressive);
  background-color: var(--background-color-progressive);
  color: #fff;
  cursor: default;
}

.page-link:disabled {
  opacity: 0.4;
  cursor: default;
}

.page-link-step {
  font-size: 1.25rem;
  line-height: 1;
}

.page-gap {
  padding: 0 var(--spacing-25);
  color: var(--color-subtle);
}
</style>
