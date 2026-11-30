<script setup>
import { onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { CdxButton, CdxInfoChip, CdxMessage, CdxProgressBar, CdxTextInput } from '@wikimedia/codex'
import { api } from '@/api'
import { useSession } from '@/stores/session'

/**
 * Where a Commons file went: the campaigns and rounds it was entered in.
 * Public campaigns show for anyone; signed in, the campaigns you run show
 * too, with each round's votes and the file's place in the results.
 * The search is kept in the address (?title=) so a lookup can be linked.
 */
const route = useRoute()
const router = useRouter()
const session = useSession()

const query = ref(String(route.query.title ?? ''))
const result = ref(null)
const loading = ref(false)
const error = ref(null)

async function run(title) {
  if (!title) {
    result.value = null
    return
  }

  loading.value = true
  error.value = null

  try {
    result.value = await api.get(`/public/files?title=${encodeURIComponent(title)}`)
  } catch (e) {
    error.value = e.message
    result.value = null
  } finally {
    loading.value = false
  }
}

function submit() {
  router.replace({ query: query.value.trim() ? { title: query.value.trim() } : {} })
}

watch(() => route.query.title, (title) => {
  query.value = String(title ?? '')
  run(query.value.trim())
})

onMounted(() => run(query.value.trim()))

const placeLabel = (n) => ['1st', '2nd', '3rd'][n - 1] ?? `${n}th`

function stateClass(state) {
  return `state-${state}`
}
</script>

<template>
  <div class="page-head">
    <div>
      <h1 class="page-title">File lookup</h1>
      <p class="page-subtitle">Find which campaigns and rounds a Commons file was entered in, and how it did</p>
    </div>
  </div>

  <form class="card file-lookup-form" @submit.prevent="submit">
    <CdxTextInput
      v-model="query"
      placeholder="Example.jpg, File:Example.jpg, or a link to the file on Commons"
      aria-label="File name or Commons link"
    />
    <CdxButton type="submit" action="progressive" weight="primary">Look up</CdxButton>
  </form>

  <p class="muted file-lookup-scope">
    <template v-if="session.isAuthenticated">
      Shows campaigns with published results, and every campaign you organize.
    </template>
    <template v-else>
      Shows campaigns whose results are published.
      <RouterLink :to="{ name: 'login', query: { redirect: route.fullPath } }">Sign in</RouterLink>
      to include campaigns you organize.
    </template>
  </p>

  <CdxMessage v-if="error" type="error">{{ error }}</CdxMessage>
  <CdxProgressBar v-if="loading" aria-label="Looking the file up" />

  <template v-else-if="result">
    <div v-if="result.campaigns.length === 0" class="card empty">
      <p>
        <strong>{{ result.title }}</strong> was not found in any campaign you can see here.
      </p>
    </div>

    <template v-else>
      <div class="card file-lookup-file">
        <a :href="result.file.descriptionUrl" target="_blank" rel="noopener" class="file-lookup-thumb">
          <img :src="result.file.thumbUrl" :alt="result.file.name" />
        </a>
        <div>
          <h2 class="section-title" style="margin: 0">{{ result.file.name }}</h2>
          <p class="muted" style="margin: 0.25rem 0 0">by {{ result.file.uploader ?? 'unknown' }}</p>
          <a :href="result.file.descriptionUrl" target="_blank" rel="noopener">View on Commons</a>
        </div>
      </div>

      <section v-for="c in result.campaigns" :key="c.slug" class="card file-lookup-campaign">
        <div class="row wrap" style="gap: 0.5rem">
          <div>
            <span class="file-lookup-project">{{ c.project }}</span>
            <h2 class="section-title" style="margin: 0">{{ c.name }}</h2>
          </div>
          <span class="spacer"></span>
          <span v-if="c.placement" class="file-lookup-place" :class="`place-${c.placement}`">
            {{ placeLabel(c.placement) }} place
          </span>
          <RouterLink
            v-if="c.reportPublished"
            :to="{ name: 'public-report', params: { slug: c.slug } }"
          >
            Results
          </RouterLink>
          <RouterLink
            v-else-if="c.detailed"
            :to="{ name: 'campaign', params: { id: c.slug } }"
          >
            Campaign
          </RouterLink>
        </div>

        <ol class="file-lookup-rounds">
          <li v-for="(r, i) in c.rounds" :key="i" :class="`method-${r.method}`">
            <span class="file-lookup-dot"></span>
            <div class="file-lookup-round">
              <strong>{{ r.name }}</strong>
              <span class="method-pill">{{ r.methodLabel }}</span>
              <CdxInfoChip v-if="c.detailed" class="state-chip" :class="stateClass(r.state)">{{ r.state }}</CdxInfoChip>
            </div>
            <p v-if="r.disqualified" class="file-lookup-dq">Disqualified: {{ r.disqualificationReason }}</p>
            <p v-else-if="c.detailed && r.position" class="muted file-lookup-standing">
              Placed {{ r.position }} of {{ r.of }}
              <template v-if="r.votes !== null"> · {{ r.votes }} vote(s)</template>
              <template v-if="r.average !== null && r.method !== 'meeting'"> · average {{ r.average }}</template>
            </p>
          </li>
        </ol>
      </section>
    </template>
  </template>
</template>

<style scoped>
.file-lookup-form {
  display: flex;
  gap: var(--spacing-75);
  align-items: center;
}

.file-lookup-form :deep(.cdx-text-input) {
  flex: 1;
}

.file-lookup-scope {
  margin: var(--spacing-75) 0 var(--spacing-150);
  font-size: var(--font-size-small);
}

.file-lookup-file {
  display: flex;
  gap: var(--spacing-125);
  align-items: center;
  margin-bottom: var(--spacing-150);
}

.file-lookup-thumb img {
  display: block;
  width: 9rem;
  height: 6.5rem;
  object-fit: cover;
  border-radius: 8px;
}

.file-lookup-campaign {
  margin-bottom: var(--spacing-100);
}

.file-lookup-project {
  font-size: 0.75rem;
  font-weight: var(--font-weight-bold);
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: var(--color-subtle);
}

.file-lookup-place {
  padding: 0.15rem 0.65rem;
  border-radius: 999px;
  font-weight: var(--font-weight-bold);
  font-size: var(--font-size-small);
  color: #1b1b1b;
  background: linear-gradient(135deg, #e9edf2, #c3cad2);
}

.file-lookup-place.place-1 { background: linear-gradient(135deg, #ffe27a, #f0b32e); }
.file-lookup-place.place-3 { background: linear-gradient(135deg, #f3c9a0, #c98a4f); }

.file-lookup-rounds {
  position: relative;
  list-style: none;
  margin: var(--spacing-100) 0 0;
  padding: 0 0 0 1.5rem;
  border-left: 2px solid var(--border-color-subtle);
  margin-left: 0.3rem;
}

.file-lookup-rounds li {
  position: relative;
  padding: var(--spacing-25) 0 var(--spacing-75);
}

.file-lookup-dot {
  position: absolute;
  left: calc(-1.5rem - 0.4rem - 1px);
  top: 0.55rem;
  width: 0.7rem;
  height: 0.7rem;
  border-radius: 50%;
  background-color: var(--accent-bg);
  border: 2px solid var(--accent);
}

.file-lookup-round {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-50);
}

.file-lookup-dq {
  margin: var(--spacing-25) 0 0;
  color: var(--color-error);
  font-size: var(--font-size-small);
}

.file-lookup-standing {
  margin: var(--spacing-25) 0 0;
  font-size: var(--font-size-small);
}

@media (max-width: 640px) {
  .file-lookup-form,
  .file-lookup-file {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
