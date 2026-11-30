<script setup>
import { onMounted, ref } from 'vue'
import { CdxButton, CdxMessage } from '@wikimedia/codex'
import { api } from '@/api'
import { formatNumber } from '@/format'

/**
 * A campaign's own history for the people running it: what was done to
 * the campaign, its rounds and their images, by whom, and when. The same
 * one-line rows as the admin activity log.
 */
const props = defineProps({ campaignId: { type: [String, Number], required: true } })

const PAGE = 25
const entries = ref([])
const total = ref(0)
const loading = ref(false)
const error = ref(null)

const timeFormat = new Intl.DateTimeFormat(undefined, {
  day: '2-digit',
  month: 'short',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
})

async function load(more = false) {
  loading.value = true
  error.value = null

  try {
    const offset = more ? entries.value.length : 0
    const data = await api.get(`/campaigns/${props.campaignId}/activity?limit=${PAGE}&offset=${offset}`)
    entries.value = more ? [...entries.value, ...data.entries] : data.entries
    total.value = data.total
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

onMounted(() => load())
</script>

<template>
  <section class="card campaign-activity">
    <div class="row">
      <h2 class="section-title" style="margin: 0">Activity</h2>
      <span class="spacer"></span>
      <span class="muted campaign-activity-count">{{ formatNumber(total) }} entries</span>
    </div>

    <CdxMessage v-if="error" type="error" inline>{{ error }}</CdxMessage>

    <p v-if="!loading && entries.length === 0" class="muted">Nothing recorded for this campaign yet.</p>

    <div v-else class="feed feed-compact campaign-activity-feed">
      <div v-for="entry in entries" :key="entry.id" class="feed-row">
        <time
          class="feed-time"
          :datetime="entry.createdAt"
          :title="[new Date(entry.createdAt).toLocaleString(), entry.ipAddress && `from ${entry.ipAddress}`].filter(Boolean).join(' · ')"
        >
          {{ timeFormat.format(new Date(entry.createdAt)) }}
        </time>
        <span class="feed-actor" :title="entry.actor">{{ entry.actor }}</span>
        <span class="feed-summary" :title="entry.summary">{{ entry.summary }}</span>
      </div>
    </div>

    <CdxButton
      v-if="entries.length < total"
      weight="quiet"
      :disabled="loading"
      class="campaign-activity-more"
      @click="load(true)"
    >
      Show older
    </CdxButton>
  </section>
</template>

<style scoped>
.campaign-activity {
  margin-top: var(--spacing-150);
}

.campaign-activity-count {
  font-size: var(--font-size-small);
}

.campaign-activity-feed {
  margin-top: var(--spacing-75);
}

.campaign-activity-more {
  margin-top: var(--spacing-75);
}
</style>
