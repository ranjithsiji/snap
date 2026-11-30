<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import {
  CdxButton,
  CdxDialog,
  CdxField,
  CdxInfoChip,
  CdxMessage,
  CdxTab,
  CdxTabs,
  CdxTextInput,
} from '@wikimedia/codex'
import { api } from '@/api'
import { formatNumber } from '@/format'

/**
 * An organizer's review of a round's images: what jurors flagged, what is
 * disqualified and why, and a search to find any one file. Disqualifying
 * or requalifying here is a decision the round's automatic rules then
 * leave alone.
 */
const props = defineProps({
  roundId: { type: [String, Number], required: true },
  // A finalized round's results are published; its images are read-only.
  readOnly: { type: Boolean, default: false },
})

const emit = defineEmits(['changed'])

const tab = ref('flagged')
const error = ref(null)
const notice = ref(null)
const busy = ref(false)

// --- Flagged -----------------------------------------------------------
const flagged = ref([])

async function loadFlagged() {
  flagged.value = (await api.get(`/rounds/${props.roundId}/flags`)).images
}

// --- Disqualified ------------------------------------------------------
const PAGE = 25
const disqualified = ref([])
const disqualifiedTotal = ref(0)
const disqualifiedOffset = ref(0)

async function loadDisqualified() {
  const data = await api.get(
    `/rounds/${props.roundId}/images?disqualified=true&limit=${PAGE}&offset=${disqualifiedOffset.value}`,
  )
  disqualified.value = data.images
  disqualifiedTotal.value = data.total
}

// --- Search ------------------------------------------------------------
const search = ref('')
const searchResults = ref(null)

async function runSearch() {
  const term = search.value.trim()

  if (term === '') {
    searchResults.value = null
    return
  }

  const data = await api.get(
    `/rounds/${props.roundId}/images?limit=20&search=${encodeURIComponent(term)}`,
  )
  searchResults.value = data
}

async function refresh() {
  error.value = null

  try {
    await Promise.all([loadFlagged(), loadDisqualified()])

    if (searchResults.value) {
      await runSearch()
    }
  } catch (e) {
    error.value = e.message
  }
}

onMounted(refresh)
watch(disqualifiedOffset, () => loadDisqualified().catch((e) => (error.value = e.message)))

// --- Actions -----------------------------------------------------------
const dqTarget = ref(null)
const dqReason = ref('')

function askDisqualify(image) {
  dqTarget.value = image
  // A flagged image's own flag is usually the reason; start from it.
  dqReason.value = image.flags?.[0]?.reason ?? ''
}

async function act(run, message) {
  busy.value = true
  error.value = null
  notice.value = null

  try {
    await run()
    notice.value = message
    await refresh()
    emit('changed')
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}

function confirmDisqualify() {
  const image = dqTarget.value

  return act(async () => {
    await api.post(`/rounds/${props.roundId}/images/${image.id}/disqualify`, {
      reason: dqReason.value.trim(),
    })
    dqTarget.value = null
  }, `Disqualified ${image.name}.`)
}

function requalify(image) {
  return act(
    () => api.post(`/rounds/${props.roundId}/images/${image.id}/requalify`),
    `Requalified ${image.name}. It is back in the round and the rules will leave it there.`,
  )
}

function dismiss(image) {
  return act(
    () => api.post(`/rounds/${props.roundId}/images/${image.id}/flags/dismiss`),
    `Dismissed the flags on ${image.name}; it stays in the round.`,
  )
}

const pageCount = computed(() => Math.max(1, Math.ceil(disqualifiedTotal.value / PAGE)))
const page = computed(() => Math.floor(disqualifiedOffset.value / PAGE) + 1)

function manualLabel(image) {
  if (image.manualStatus === 'disqualified') return `by ${image.manualBy}`
  if (image.manualStatus === 'qualified') return `kept by ${image.manualBy}`
  return 'by rule'
}
</script>

<template>
  <section class="card image-review">
    <div class="row wrap image-review-head">
      <h2 class="section-title" style="margin: 0">Image review</h2>
      <span class="spacer"></span>
      <span class="muted image-review-hint">
        Disqualify or requalify a single image. The round’s rules will not override your decision.
      </span>
    </div>

    <CdxMessage v-if="readOnly" type="notice" inline>
      This round is finalized, so its images can no longer be disqualified or requalified.
    </CdxMessage>
    <CdxMessage v-if="error" type="error" inline>{{ error }}</CdxMessage>
    <CdxMessage v-if="notice" type="success" inline>{{ notice }}</CdxMessage>

    <CdxTabs v-model:active="tab" framed>
      <CdxTab name="flagged" :label="`Flagged (${flagged.length})`">
        <p v-if="flagged.length === 0" class="muted image-review-empty">
          No open flags. When a juror flags an image as ineligible, it appears here for you to decide.
        </p>

        <ul v-else class="review-list">
          <li v-for="image in flagged" :key="image.id" class="review-row">
            <img :src="image.tileUrl" :alt="image.name" class="review-thumb" loading="lazy" />
            <div class="review-body">
              <a :href="image.descriptionUrl" target="_blank" rel="noopener" class="review-title">
                {{ image.name }}
              </a>
              <span class="muted review-meta">
                {{ image.uploader ?? 'Unknown uploader' }} · {{ formatNumber(image.voteCount) }} vote(s)
              </span>
              <ul class="review-flags">
                <li v-for="flag in image.flags" :key="flag.id">
                  <strong>{{ flag.juror }}</strong>: {{ flag.reason }}
                </li>
              </ul>
            </div>
            <div v-if="!readOnly" class="review-actions">
              <CdxButton action="destructive" :disabled="busy" @click="askDisqualify(image)">
                Disqualify
              </CdxButton>
              <CdxButton weight="quiet" :disabled="busy" @click="dismiss(image)">Keep it</CdxButton>
            </div>
          </li>
        </ul>
      </CdxTab>

      <CdxTab name="disqualified" :label="`Disqualified (${formatNumber(disqualifiedTotal)})`">
        <p v-if="disqualifiedTotal === 0" class="muted image-review-empty">
          Nothing is disqualified in this round.
        </p>

        <template v-else>
          <ul class="review-list">
            <li v-for="image in disqualified" :key="image.id" class="review-row">
              <img :src="image.tileUrl" :alt="image.name" class="review-thumb" loading="lazy" />
              <div class="review-body">
                <a :href="image.descriptionUrl" target="_blank" rel="noopener" class="review-title">
                  {{ image.name }}
                </a>
                <span class="review-reason">{{ image.disqualificationReason }}</span>
                <span class="muted review-meta">
                  {{ manualLabel(image) }} · {{ image.uploader ?? 'Unknown uploader' }}
                </span>
              </div>
              <div v-if="!readOnly" class="review-actions">
                <CdxButton :disabled="busy" @click="requalify(image)">Requalify</CdxButton>
              </div>
            </li>
          </ul>

          <div v-if="pageCount > 1" class="row review-pager">
            <CdxButton weight="quiet" :disabled="page === 1" @click="disqualifiedOffset -= PAGE">Previous</CdxButton>
            <span class="muted">Page {{ page }} of {{ pageCount }}</span>
            <CdxButton weight="quiet" :disabled="page === pageCount" @click="disqualifiedOffset += PAGE">Next</CdxButton>
          </div>
        </template>
      </CdxTab>

      <CdxTab name="find" label="Find an image">
        <form class="row review-search" @submit.prevent="runSearch">
          <CdxTextInput
            v-model="search"
            placeholder="File name, e.g. Kaefer-JR-T3-I133"
            aria-label="Search the round's images by file name"
          />
          <CdxButton type="submit" action="progressive">Search</CdxButton>
        </form>

        <p v-if="searchResults && searchResults.total === 0" class="muted image-review-empty">
          No image in this round matches “{{ search }}”.
        </p>

        <ul v-else-if="searchResults" class="review-list">
          <li v-for="image in searchResults.images" :key="image.id" class="review-row">
            <img :src="image.tileUrl" :alt="image.name" class="review-thumb" loading="lazy" />
            <div class="review-body">
              <a :href="image.descriptionUrl" target="_blank" rel="noopener" class="review-title">
                {{ image.name }}
              </a>
              <span v-if="image.isDisqualified" class="review-reason">{{ image.disqualificationReason }}</span>
              <span class="muted review-meta">
                <CdxInfoChip v-if="image.isDisqualified" status="error">disqualified</CdxInfoChip>
                <CdxInfoChip v-else status="success">in the round</CdxInfoChip>
                {{ image.uploader ?? 'Unknown uploader' }} · {{ formatNumber(image.voteCount) }} vote(s)
              </span>
            </div>
            <div v-if="!readOnly" class="review-actions">
              <CdxButton v-if="image.isDisqualified" :disabled="busy" @click="requalify(image)">
                Requalify
              </CdxButton>
              <CdxButton v-else action="destructive" :disabled="busy" @click="askDisqualify(image)">
                Disqualify
              </CdxButton>
            </div>
          </li>
          <li v-if="searchResults.total > searchResults.images.length" class="muted review-more">
            Showing {{ searchResults.images.length }} of {{ formatNumber(searchResults.total) }} — narrow the search.
          </li>
        </ul>
      </CdxTab>
    </CdxTabs>

    <CdxDialog
      :open="dqTarget !== null"
      title="Disqualify image"
      :subtitle="dqTarget?.name"
      :primary-action="{ label: 'Disqualify', actionType: 'destructive', disabled: busy || !dqReason.trim() }"
      :default-action="{ label: 'Cancel' }"
      @primary="confirmDisqualify"
      @default="dqTarget = null"
      @update:open="(open) => { if (!open) dqTarget = null }"
    >
      <CdxField>
        <template #label>Reason</template>
        <template #description>
          Recorded with the image and in the activity log. Votes already cast on it are kept but no
          longer count towards the results.
        </template>
        <CdxTextInput v-model="dqReason" placeholder="e.g. Copyright violation" />
      </CdxField>
    </CdxDialog>
  </section>
</template>

<style scoped>
.image-review {
  margin-top: var(--spacing-150);
}

.image-review-head {
  margin-bottom: var(--spacing-75);
  gap: var(--spacing-50);
}

.image-review-hint {
  font-size: var(--font-size-small);
}

.image-review-empty {
  margin: var(--spacing-100) 0;
}

.review-list {
  list-style: none;
  margin: var(--spacing-75) 0 0;
  padding: 0;
}

.review-row {
  display: grid;
  grid-template-columns: 4.5rem minmax(0, 1fr) auto;
  gap: var(--spacing-100);
  align-items: center;
  padding: var(--spacing-75) 0;
  border-bottom: 1px solid var(--border-color-subtle);
}

.review-row:last-child {
  border-bottom: 0;
}

.review-thumb {
  width: 4.5rem;
  height: 4.5rem;
  object-fit: cover;
  border-radius: 6px;
  background-color: var(--background-color-interactive-subtle);
  /* If Commons cannot serve the thumbnail, keep the alt text inside the
     box rather than spilling over the row. */
  overflow: hidden;
  font-size: 0.6875rem;
  color: var(--color-subtle);
}

.review-body {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-12);
  min-width: 0;
}

.review-title {
  color: var(--color-link);
  text-decoration: none;
  font-weight: var(--font-weight-bold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.review-title:hover {
  text-decoration: underline;
}

.review-reason {
  color: var(--color-error);
  font-size: var(--font-size-small);
}

.review-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-50);
  font-size: var(--font-size-small);
}

.review-flags {
  margin: var(--spacing-25) 0 0;
  padding-left: var(--spacing-100);
  font-size: var(--font-size-small);
  border-left: 3px solid var(--accent-amber, #f0a92e);
  list-style: none;
}

.review-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--spacing-50);
}

.review-search {
  gap: var(--spacing-50);
  margin-top: var(--spacing-100);
}

.review-search :deep(.cdx-text-input) {
  flex: 1;
  max-width: 28rem;
}

.review-pager {
  justify-content: center;
  gap: var(--spacing-100);
  margin-top: var(--spacing-75);
}

.review-more {
  padding-top: var(--spacing-75);
  font-size: var(--font-size-small);
}

@media (max-width: 640px) {
  .review-row {
    grid-template-columns: 3.5rem minmax(0, 1fr);
  }

  .review-thumb {
    width: 3.5rem;
    height: 3.5rem;
  }

  .review-actions {
    grid-column: 1 / -1;
    justify-content: flex-start;
  }
}
</style>
