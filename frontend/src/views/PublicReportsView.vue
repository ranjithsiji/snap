<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { CdxMessage, CdxProgressBar } from '@wikimedia/codex'
import { api } from '@/api'
import { accentFor, formatDate, formatNumber } from '@/format'

/** Every published results report — public, like the reports themselves. */
const reports = ref([])
const loading = ref(true)
const error = ref(null)

onMounted(async () => {
  try {
    reports.value = (await api.get('/public/reports')).reports
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="page-head">
    <div>
      <h1 class="page-title">Results</h1>
      <p class="page-subtitle">Published results of campaigns judged with Snap</p>
    </div>
    <RouterLink :to="{ name: 'file-lookup' }" class="results-lookup-link">Look up a file</RouterLink>
  </div>

  <CdxMessage v-if="error" type="error">{{ error }}</CdxMessage>
  <CdxProgressBar v-if="loading" aria-label="Loading results" />

  <div v-else-if="reports.length === 0" class="card empty">
    <p>No results have been published yet.</p>
  </div>

  <div v-else class="report-cards">
    <RouterLink
      v-for="r in reports"
      :key="r.slug"
      :to="{ name: 'public-report', params: { slug: r.slug } }"
      class="card card-link report-card"
      :class="accentFor(r.campaign)"
    >
      <div class="report-card-cover">
        <img v-if="r.cover" :src="r.cover" alt="" loading="lazy" />
      </div>
      <div class="report-card-body">
        <span class="report-card-project">{{ r.project }}</span>
        <h2 class="report-card-title">{{ r.campaign }}</h2>
        <span class="muted report-card-meta">
          <template v-if="r.entries">{{ formatNumber(r.entries) }} entries · </template>
          published {{ formatDate(r.publishedAt) }}
        </span>
      </div>
    </RouterLink>
  </div>
</template>

<style scoped>
.report-cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(17rem, 100%), 1fr));
  gap: var(--spacing-150);
}

.report-card {
  display: flex;
  flex-direction: column;
  padding: 0;
  overflow: hidden;
  color: inherit;
  text-decoration: none;
}

.report-card-cover {
  aspect-ratio: 16 / 10;
  background-image: linear-gradient(135deg, var(--accent-bg), var(--accent));
}

.report-card-cover img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.report-card-body {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-25);
  padding: var(--spacing-100) var(--spacing-125) var(--spacing-125);
}

.report-card-project {
  font-size: 0.75rem;
  font-weight: var(--font-weight-bold);
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: var(--accent-fg);
}

.report-card-title {
  margin: 0;
  font-size: var(--font-size-large);
}

.report-card-meta {
  font-size: var(--font-size-small);
}
</style>
