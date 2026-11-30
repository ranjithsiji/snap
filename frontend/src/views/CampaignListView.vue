<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import {
  CdxButton,
  CdxIcon,
  CdxInfoChip,
  CdxMessage,
  CdxProgressBar,
  CdxTab,
  CdxTabs,
} from '@wikimedia/codex'
import { cdxIconNext } from '@wikimedia/codex-icons'
import { api } from '@/api'
import { useSession } from '@/stores/session'
import { accentFor, formatNumber, initialsOf } from '@/format'

const session = useSession()
const router = useRouter()

const campaigns = ref([])
const loading = ref(true)
const error = ref(null)

// Finished campaigns are archived rather than deleted; they are kept in
// their own tab so the default view lists only what is being run now.
const tab = ref('active')
const active = computed(() => campaigns.value.filter((c) => !c.isArchived))
const archived = computed(() => campaigns.value.filter((c) => c.isArchived))
const shown = computed(() => (tab.value === 'archived' ? archived.value : active.value))

onMounted(async () => {
  try {
    campaigns.value = (await api.get('/campaigns')).campaigns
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
      <h1 class="page-title">Campaigns</h1>
      <p class="page-subtitle">Contests and their judging rounds</p>
    </div>
    <CdxButton
      v-if="session.isAdministrator"
      action="progressive"
      weight="primary"
      @click="router.push({ name: 'campaign-new' })"
    >
      New campaign
    </CdxButton>
  </div>

  <CdxMessage v-if="error" type="error">{{ error }}</CdxMessage>
  <CdxProgressBar v-if="loading" aria-label="Loading campaigns" />

  <template v-else>
    <CdxTabs v-model:active="tab" framed style="margin-bottom: 1rem">
      <CdxTab name="active" :label="`Active (${active.length})`" />
      <CdxTab name="archived" :label="`Archived (${archived.length})`" />
    </CdxTabs>

    <div v-if="shown.length === 0" class="card empty">
      <template v-if="tab === 'archived'">
        <p>No archived campaigns. A finished campaign can be archived from its own page.</p>
      </template>
      <template v-else>
        <p>{{ archived.length ? 'No active campaigns.' : 'No campaigns yet.' }}</p>
        <CdxButton
          v-if="session.isAdministrator"
          action="progressive"
          weight="primary"
          @click="router.push({ name: 'campaign-new' })"
        >
          Create a campaign
        </CdxButton>
      </template>
    </div>

    <div v-else class="stack">
      <div
        v-for="campaign in shown"
        :key="campaign.id"
        class="card card-link"
        :class="accentFor(campaign.name)"
        tabindex="0"
        role="link"
        @click="router.push({ name: 'campaign', params: { id: campaign.slug } })"
        @keydown.enter.self="router.push({ name: 'campaign', params: { id: campaign.slug } })"
      >
        <div class="row wrap card-row">
          <span class="avatar" aria-hidden="true">{{ initialsOf(campaign.name) }}</span>
          <div>
            <h2 class="section-title">{{ campaign.name }}</h2>
            <p class="muted" style="margin: 0; font-size: 0.875rem">
              {{ campaign.sourceSummary || 'No source configured' }} ·
              {{ formatNumber(campaign.imageCount) }} image(s)
            </p>
          </div>

          <span class="spacer"></span>

          <CdxInfoChip v-if="campaign.year">{{ campaign.year }}</CdxInfoChip>
          <CdxInfoChip v-if="!campaign.importedAt" status="warning">Not imported</CdxInfoChip>
          <CdxInfoChip v-if="campaign.isArchived">Archived</CdxInfoChip>
          <CdxButton
            weight="quiet"
            @click.stop="router.push({ name: 'campaign', params: { id: campaign.slug } })"
          >
            View rounds <CdxIcon :icon="cdxIconNext" />
          </CdxButton>
        </div>
      </div>
    </div>
  </template>
</template>
