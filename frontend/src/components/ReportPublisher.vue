<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { CdxButton, CdxCheckbox, CdxField, CdxMessage, CdxTextInput } from '@wikimedia/codex'
import { api } from '@/api'
import { formatDate } from '@/format'

/**
 * Publishing a campaign's results as a public page. The page is a
 * snapshot: publishing again rebuilds it from the rounds as they are now.
 */
const props = defineProps({ campaignId: { type: [String, Number], required: true } })

const status = ref(null)
const winners = ref('10')
const includeComments = ref(false)
const busy = ref(false)
const error = ref(null)
const notice = ref(null)

async function load() {
  status.value = await api.get(`/campaigns/${props.campaignId}/report`)

  if (status.value.report) {
    winners.value = String(status.value.report.winners)
    includeComments.value = status.value.report.includesComments
  }
}

onMounted(() => load().catch((e) => (error.value = e.message)))

async function publish() {
  busy.value = true
  error.value = null
  notice.value = null
  const again = Boolean(status.value?.report)

  try {
    await api.post(`/campaigns/${props.campaignId}/report`, {
      winners: Number(winners.value) || 10,
      includeComments: includeComments.value,
    })
    await load()
    notice.value = again ? 'Results republished from the rounds as they are now.' : 'Results published.'
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}

async function unpublish() {
  busy.value = true
  error.value = null
  notice.value = null

  try {
    await api.delete(`/campaigns/${props.campaignId}/report`)
    await load()
    notice.value = 'Results unpublished. The public page is gone.'
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="card report-publisher">
    <h2 class="section-title" style="margin-top: 0">Public results</h2>

    <CdxMessage v-if="error" type="error" inline>{{ error }}</CdxMessage>
    <CdxMessage v-if="notice" type="success" inline>{{ notice }}</CdxMessage>

    <template v-if="status">
      <p v-if="!status.winnersRound" class="muted">
        Finalize a round to publish results. The winners are taken from the last finalized round —
        normally the jury meeting.
      </p>

      <template v-else>
        <p v-if="status.report" class="report-publisher-live">
          <span class="report-publisher-dot" aria-hidden="true"></span>
          Published {{ formatDate(status.report.publishedAt) }} by {{ status.report.publishedBy }} ·
          <RouterLink :to="{ name: 'public-report', params: { slug: status.report.slug } }">View the page</RouterLink>
        </p>
        <p class="muted report-publisher-from">
          Winners from <strong>{{ status.winnersRound.name }}</strong> ({{ status.winnersRound.method }}).
        </p>

        <div class="row report-publisher-fields">
          <CdxField>
            <template #label>Winners shown</template>
            <CdxTextInput v-model="winners" input-type="number" min="1" :max="status.maxWinners" />
          </CdxField>
        </div>
        <CdxCheckbox v-model="includeComments">
          Include juror comments
          <template #description>Jurors’ notes on the winning images appear on the public page.</template>
        </CdxCheckbox>

        <div class="row report-publisher-actions">
          <CdxButton action="progressive" weight="primary" :disabled="busy" @click="publish">
            {{ status.report ? 'Republish' : 'Publish results' }}
          </CdxButton>
          <CdxButton v-if="status.report" action="destructive" weight="quiet" :disabled="busy" @click="unpublish">
            Unpublish
          </CdxButton>
        </div>
      </template>
    </template>
  </section>
</template>

<style scoped>
.report-publisher {
  margin-bottom: var(--spacing-150);
  border-top: 3px solid var(--accent-purple, #9b74e8);
}

.report-publisher-live {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-35, 0.375rem);
  margin: 0 0 var(--spacing-50);
  font-weight: var(--font-weight-bold);
}

.report-publisher-dot {
  width: 0.5rem;
  height: 0.5rem;
  border-radius: 50%;
  background-color: var(--accent-green, #4cb866);
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent-green, #4cb866) 25%, transparent);
}

.report-publisher-from {
  margin: 0 0 var(--spacing-75);
  font-size: var(--font-size-small);
}

.report-publisher-fields :deep(.cdx-text-input) {
  max-width: 7rem;
}

.report-publisher-actions {
  gap: var(--spacing-50);
  margin-top: var(--spacing-100);
}
</style>
