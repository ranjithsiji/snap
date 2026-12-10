<script setup>
import { ref, watch } from 'vue'
import { CdxButton, CdxMessage } from '@wikimedia/codex'
import CommonsLookup from '@/components/CommonsLookup.vue'
import { api } from '@/api'

/**
 * The people who run a campaign's rounds. Whoever manages the campaign —
 * its project's lead, or an admin for a standalone campaign — adds and
 * removes them; everyone who can open the campaign sees the list.
 *
 * Organizing does not exclude judging: an organizer can also sit on any
 * round's jury, added there like any other juror.
 */
const props = defineProps({
  campaignId: { type: [String, Number], required: true },
  organizers: { type: Array, default: () => [] },
  canManage: { type: Boolean, default: false },
  standalone: { type: Boolean, default: false },
})

const list = ref([...props.organizers])
watch(() => props.organizers, (value) => (list.value = [...value]))

const username = ref('')
const busy = ref(false)
const error = ref(null)
const notice = ref(null)

async function add() {
  const name = username.value.trim()
  if (!name) return

  busy.value = true
  error.value = null
  notice.value = null

  try {
    const data = await api.post(`/campaigns/${props.campaignId}/organizers`, { username: name })
    list.value = data.organizers
    username.value = ''
    notice.value = `${name} can now run this campaign's rounds.`
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}

async function remove(organizer) {
  busy.value = true
  error.value = null
  notice.value = null

  try {
    const data = await api.delete(`/campaigns/${props.campaignId}/organizers/${organizer.userId}`)
    list.value = data.organizers
    notice.value = `${organizer.username} no longer organizes this campaign. Any jury seats they hold are unchanged.`
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="card campaign-organizers">
    <h2 class="section-title" style="margin-top: 0">Organizers</h2>
    <p class="muted campaign-organizers-intro">
      <template v-if="standalone">
        This campaign is not part of a project, so its organizers are the people who run it: they
        create its rounds, import images, choose jurors and publish the results.
      </template>
      <template v-else>
        Organizers run this campaign's rounds alongside the project's lead.
      </template>
      An organizer can also judge — add them as a juror on any round.
    </p>

    <CdxMessage v-if="error" type="error" inline>{{ error }}</CdxMessage>
    <CdxMessage v-if="notice" type="success" inline>{{ notice }}</CdxMessage>

    <p v-if="list.length === 0" class="muted">No organizers yet.</p>
    <ul v-else class="campaign-organizers-list">
      <li v-for="o in list" :key="o.userId">
        <span class="avatar campaign-organizers-avatar" aria-hidden="true">{{ o.username.slice(0, 1).toUpperCase() }}</span>
        <span class="campaign-organizers-name">
          <strong>{{ o.username }}</strong>
          <span v-if="o.appointedBy" class="muted">added by {{ o.appointedBy }}</span>
        </span>
        <CdxButton v-if="canManage" weight="quiet" action="destructive" :disabled="busy" @click="remove(o)">
          Remove
        </CdxButton>
      </li>
    </ul>

    <form v-if="canManage" class="campaign-organizers-add" @submit.prevent="add">
      <CommonsLookup v-model="username" kind="users" placeholder="Wikimedia username" />
      <CdxButton type="submit" action="progressive" :disabled="busy || !username.trim()">Add organizer</CdxButton>
    </form>
  </section>
</template>

<style scoped>
.campaign-organizers {
  margin-bottom: var(--spacing-150);
}

.campaign-organizers-intro {
  margin: 0 0 var(--spacing-75);
  font-size: var(--font-size-small);
}

.campaign-organizers-list {
  list-style: none;
  margin: 0 0 var(--spacing-75);
  padding: 0;
}

.campaign-organizers-list li {
  display: flex;
  align-items: center;
  gap: var(--spacing-75);
  padding: var(--spacing-50) 0;
  border-bottom: 1px solid var(--border-color-subtle);
}

.campaign-organizers-list li:last-child {
  border-bottom: 0;
}

.campaign-organizers-avatar {
  width: 2rem;
  height: 2rem;
  border-radius: 50%;
  font-size: 0.8125rem;
}

.campaign-organizers-name {
  flex: 1;
  display: flex;
  flex-direction: column;
  font-size: var(--font-size-small);
}

.campaign-organizers-add {
  display: flex;
  gap: var(--spacing-50);
  align-items: flex-start;
}

.campaign-organizers-add :deep(.cdx-lookup),
.campaign-organizers-add > :first-child {
  flex: 1;
}
</style>
