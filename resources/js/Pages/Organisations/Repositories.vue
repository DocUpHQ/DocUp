<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The organisation's repositories (§8.3.3, §8.3.6, §8.3.7; RM-39): the accounts
  they are read with, what one account can reach, and each webhook.

  🛑 Names and descriptions in the list come from the provider. They are shown
  as text, never as markup, and the server has already refused the ones it
  does not trust.

  🛑 A token is sent once and never comes back. A webhook's secret is shown
  once: the server flashes it for the one page view that follows.
-->
<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import CodedText from '@/Components/CodedText.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import StatusLine from '@/Components/StatusLine.vue'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  accounts: { type: Array, required: true },
  repositories: { type: Array, required: true },
  providers: { type: Array, required: true },
  browse: { type: Object, default: null },
  status: { type: String, default: null },

  // §8.1.7: false while this installation builds nothing.
  builds_enabled: { type: Boolean, required: true },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

// 🛑 RM-694 (§8.13.6): from flash data, which Inertia keeps out of history, so Back never shows it again.
const webhook = computed(() => usePage().flash?.webhook ?? null)

const base = computed(() => `/o/${props.organisation.slug}`)
const page = computed(() => `${base.value}/repositories`)
const errors = computed(() => usePage().props.errors ?? {})

// A message chosen by a code. A code with no message shows as itself, so it is
// seen rather than left blank.
const message = (group, code) => props.t[group]?.[code] ?? code

/* How a webhook's state looks. Its name, from the message file, says it in words. */
const WEBHOOK_TONES = { provisioned: 'success', manual_required: 'warning', failed: 'danger' }

const accountForm = useForm({
  provider: props.providers[0]?.id ?? '',
  host: '',
  name: '',
  token: '',
  username: '',
})
const addressForm = useForm({ url: '', account: '' })

const provider = computed(() => props.providers.find((p) => p.id === accountForm.provider))
const browsed = computed(() => props.accounts.find((a) => a.id === props.browse?.account))
const asksForHost = computed(() => provider.value && !provider.value.fixed_host)

const nextPage = computed(() => {
  const query = new URLSearchParams({ account: props.browse.account, cursor: props.browse.next })
  if (props.browse.owner) query.set('owner', props.browse.owner)
  return `${page.value}?${query}`
})

function addAccount() {
  accountForm
    .transform((data) => ({ ...data, host: data.host || null, username: data.username || null }))
    .post(`${base.value}/source-accounts`, {
      preserveScroll: true,
      onSuccess: () => accountForm.reset('host', 'name', 'username'),
      // The token leaves the page whatever the answer was.
      onFinish: () => accountForm.reset('token'),
    })
}

function removeAccount(account) {
  router.delete(`${base.value}/source-accounts/${account.id}`, { preserveScroll: true })
}

function connectByAddress() {
  addressForm
    .transform((data) => ({ ...data, account: data.account || null }))
    .post(page.value, { preserveScroll: true, onSuccess: () => addressForm.reset() })
}

/*
 * The row a Connect was pressed in, so its refusal is shown there and not
 * under the address form further down, which nobody used (RM-785, B39-11).
 */
const connecting = ref(null)

function connectListed(repository) {
  connecting.value = repository.id
  router.post(
    page.value,
    { url: repository.url, provider_repo_id: repository.id, account: props.browse.account },
    { preserveScroll: true, onSuccess: () => (connecting.value = null) },
  )
}

/*
 * RM-822: GitLab's signing token, taken where the API takes it. It is sent once
 * and the field is emptied whatever the answer, as the account token is.
 */
const signingForm = useForm({ signing_token: '' })

function useSigningToken() {
  signingForm.post(`${page.value}/${webhook.value.id}/webhook`, {
    preserveScroll: true,
    onFinish: () => signingForm.reset('signing_token'),
  })
}

function setUpWebhook(repository, newSecret) {
  router.post(
    `${page.value}/${repository.id}/webhook`,
    { new_secret: newSecret },
    // The steps appear at the top of the page.
    { preserveScroll: false },
  )
}
</script>

<template>
  <Head :title="fill(t.title, { organisation: organisation.name })" />

  <PageBody>
    <PageHeader :title="t.heading" :intro="t.intro" />

    <PageNotice v-if="!builds_enabled" tone="warning" role="note" data-testid="builds-off">
      {{ t.builds_off }}
    </PageNotice>

    <PageNotice v-if="status" tone="success" data-testid="status">
      {{ message('statuses', status) }}
    </PageNotice>
    <PageNotice
      v-if="errors.webhook || errors.account"
      tone="danger"
      role="alert"
      data-testid="refusal"
    >
      {{ errors.webhook || errors.account }}
    </PageNotice>

    <PagePanel
      v-if="webhook"
      :title="fill(t.manual_heading, { name: webhook.repository })"
      class="border-warning/60"
      data-testid="webhook-steps"
    >
      <p>{{ webhook.reason }}</p>
      <p class="mt-2">{{ t.manual_intro }}</p>
      <dl
        class="mt-4 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[minmax(9rem,auto)_1fr] [&_dd]:min-w-0 [&_dt]:font-semibold"
      >
        <dt>{{ t.manual_url }}</dt>
        <dd>
          <code class="font-mono break-all">{{ webhook.url }}</code>
        </dd>
        <dt>{{ t.manual_type }}</dt>
        <dd>
          <code class="font-mono">{{ webhook.content_type }}</code>
        </dd>
        <dt>{{ t.manual_events }}</dt>
        <dd v-if="webhook.events.length">
          <code class="font-mono">{{ webhook.events.join(', ') }}</code>
        </dd>
        <dd v-else>{{ t.manual_events_generic }}</dd>
        <dt>{{ t.manual_secret }}</dt>
        <dd v-if="webhook.secret">
          <code class="font-mono break-all" data-testid="webhook-secret">{{ webhook.secret }}</code>
          <p class="text-muted-foreground mt-1">{{ t.manual_secret_once }}</p>
        </dd>
        <dd v-else>{{ t.manual_secret_kept }}</dd>
      </dl>
      <form
        v-if="webhook.provider === 'gitlab'"
        class="mt-5 flex flex-col gap-3"
        data-testid="signing-token-form"
        @submit.prevent="useSigningToken"
      >
        <FormField
          v-model="signingForm.signing_token"
          name="signing_token"
          type="password"
          :label="t.signing_token"
          :help="t.signing_token_help"
          :error="signingForm.errors.signing_token"
          required
          maxlength="256"
          autocomplete="new-password"
          data-1p-ignore
          data-lpignore="true"
          data-bwignore
          spellcheck="false"
          class="[&_input]:font-mono"
        />
        <div>
          <Button type="submit" variant="outline" :disabled="signingForm.processing">
            {{ t.signing_token_use }}
          </Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.connected_heading" flush>
      <Table v-if="repositories.length" :label="t.connected_heading" class="min-w-[36rem]">
        <thead>
          <tr>
            <th scope="col">{{ t.repository }}</th>
            <th scope="col">{{ t.webhook }}</th>
            <th scope="col">
              <span class="sr-only">{{ t.actions }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="repository in repositories" :key="repository.id">
            <th scope="row" class="break-all">{{ repository.name }}</th>
            <td>
              <StatusLine :tone="WEBHOOK_TONES[repository.webhook_state] ?? 'neutral'">
                {{ message('webhook_states', repository.webhook_state) }}
              </StatusLine>
            </td>
            <td>
              <span class="flex flex-wrap justify-end gap-2">
                <Button
                  v-if="repository.webhook_state !== 'provisioned'"
                  type="button"
                  variant="outline"
                  size="sm"
                  :aria-label="fill(t.set_up_named, { name: repository.name })"
                  @click="setUpWebhook(repository, false)"
                >
                  {{ t.set_up }}
                </Button>
                <!-- RM-785 (B39-12): the old secret stops working at once, so it asks first. -->
                <ConfirmButton
                  :label="t.new_secret"
                  :question="fill(t.new_secret_question, { name: repository.name })"
                  :cancel="t.cancel"
                  :aria-label="fill(t.new_secret_named, { name: repository.name })"
                  data-testid="new-secret"
                  @confirm="setUpWebhook(repository, true)"
                />
              </span>
            </td>
          </tr>
        </tbody>
      </Table>
      <p v-else class="text-muted-foreground p-5 text-sm">{{ t.none_connected }}</p>
    </PagePanel>

    <PagePanel
      v-if="browse"
      :title="fill(t.browse_heading, { name: browsed?.name ?? '' })"
      flush
      data-testid="browse"
    >
      <!-- A plain GET form: the choice is in the address, so it can be reloaded. -->
      <form :action="page" method="get" class="flex flex-wrap items-end gap-3 border-b p-5">
        <input type="hidden" name="account" :value="browse.account" />
        <LabelledField id="owner" v-slot="{ id }" :label="t.owner" class="min-w-0 flex-[0_1_20rem]">
          <NativeSelect
            v-if="browse.owners"
            :id="id"
            name="owner"
            :model-value="browse.owner ?? ''"
            :required="browse.needs_owner"
          >
            <option value="">{{ browse.needs_owner ? t.choose_owner : t.all_owners }}</option>
            <option v-for="owner in browse.owners" :key="owner" :value="owner">
              {{ owner }}
            </option>
          </NativeSelect>
          <Input
            v-else
            :id="id"
            name="owner"
            :default-value="browse.owner ?? ''"
            :required="browse.needs_owner"
          />
        </LabelledField>
        <Button type="submit" variant="outline">{{ t.show }}</Button>
      </form>

      <div v-if="browse.refusal" class="p-5">
        <PageNotice tone="danger" role="alert" data-testid="browse-refusal">{{
          browse.refusal
        }}</PageNotice>
      </div>
      <template v-else>
        <Table
          v-if="browse.repositories.length"
          :label="fill(t.browse_heading, { name: browsed?.name ?? '' })"
          class="min-w-[36rem]"
        >
          <tbody>
            <tr v-for="repository in browse.repositories" :key="repository.id">
              <th scope="row">
                <span class="font-semibold break-all">{{ repository.name }}</span>
                <span
                  v-if="repository.description"
                  class="text-muted-foreground block font-normal"
                  >{{ repository.description }}</span
                >
              </th>
              <td>
                {{ repository.private ? t.private : t.public
                }}<template v-if="repository.archived">, {{ t.archived }}</template>
              </td>
              <td class="text-right">
                <StatusBadge v-if="repository.connected" tone="success">
                  {{ t.connected_already }}
                </StatusBadge>
                <Button
                  v-else
                  type="button"
                  size="sm"
                  :aria-label="fill(t.connect_named, { name: repository.name })"
                  @click="connectListed(repository)"
                >
                  {{ t.connect }}
                </Button>
                <p
                  v-if="connecting === repository.id && errors.url"
                  role="alert"
                  class="text-destructive mt-2 text-left text-sm"
                  data-testid="row-refusal"
                >
                  {{ errors.url }}
                </p>
              </td>
            </tr>
          </tbody>
        </Table>
        <p v-else class="text-muted-foreground p-5 text-sm">{{ t.none_listed }}</p>
        <p
          v-if="browse.left_out"
          class="text-muted-foreground border-t px-5 py-3 text-sm"
          data-testid="left-out"
        >
          {{ browse.left_out_label }}
        </p>
        <p v-if="browse.next" class="border-t px-5 py-3">
          <Button as-child variant="outline" size="sm">
            <a :href="nextPage" data-testid="next-page">{{ t.next_page }}</a>
          </Button>
        </p>
      </template>
    </PagePanel>

    <div class="flex flex-wrap items-start gap-6">
      <PagePanel
        :title="t.connections"
        :intro="t.connections_intro"
        flush
        class="min-w-0 flex-[3_1_26rem]"
      >
        <ul v-if="accounts.length" class="divide-y text-sm">
          <li
            v-for="account in accounts"
            :key="account.id"
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-5 py-3"
          >
            <span class="flex min-w-0 flex-col">
              <span class="font-semibold break-words">{{ account.name }}</span>
              <span class="text-muted-foreground break-all">{{ account.host }}</span>
            </span>
            <span class="flex flex-wrap gap-2">
              <Button v-if="account.can_browse" as-child variant="outline" size="sm">
                <a
                  :href="`${page}?account=${account.id}`"
                  :aria-label="fill(t.browse_named, { name: account.name })"
                  >{{ t.browse }}</a
                >
              </Button>
              <ConfirmButton
                :label="t.remove"
                :question="fill(t.remove_question, { name: account.name })"
                :cancel="t.cancel"
                :aria-label="fill(t.remove_named, { name: account.name })"
                @confirm="removeAccount(account)"
              />
            </span>
          </li>
        </ul>
        <p v-else class="text-muted-foreground p-5 text-sm">{{ t.no_connections }}</p>

        <form
          class="flex flex-col gap-4 border-t p-5"
          data-testid="account-form"
          @submit.prevent="addAccount"
        >
          <LabelledField id="provider" v-slot="{ id }" :label="t.provider">
            <NativeSelect
              :id="id"
              v-model="accountForm.provider"
              name="provider"
              aria-describedby="token-help"
            >
              <option v-for="p in providers" :key="p.id" :value="p.id">{{ p.name }}</option>
            </NativeSelect>
          </LabelledField>
          <p id="token-help" class="text-muted-foreground text-sm [&_code]:font-mono">
            <CodedText :text="String(message('token_help', accountForm.provider))" />
          </p>
          <template v-if="asksForHost">
            <FormField
              v-model="accountForm.host"
              :label="t.host"
              name="host"
              :placeholder="provider.usual_host ?? undefined"
              :required="!provider.usual_host"
              :error="accountForm.errors.host"
            />
            <p class="text-muted-foreground text-sm [&_code]:font-mono">
              <CodedText :text="t.host_help" />
            </p>
          </template>
          <FormField
            v-model="accountForm.name"
            :label="t.name"
            name="name"
            required
            maxlength="120"
            :error="accountForm.errors.name"
          />
          <!--
            RM-339: a credential for the forge, never the person's own. Chrome
            ignores autocomplete="off" beside a password field and filled in the
            dashboard sign-in; "new-password" is the value it honours. The
            data-* attributes ask password managers to leave the fields alone.
          -->
          <FormField
            v-model="accountForm.token"
            :label="t.token"
            name="token"
            type="password"
            autocomplete="new-password"
            data-1p-ignore
            data-lpignore="true"
            data-bwignore
            required
            :error="accountForm.errors.token"
          />
          <FormField
            v-model="accountForm.username"
            :label="t.username"
            name="username"
            autocomplete="off"
            data-1p-ignore
            data-lpignore="true"
            data-bwignore
            :error="accountForm.errors.username"
          />
          <div>
            <Button type="submit" :disabled="accountForm.processing">{{ t.add_connection }}</Button>
          </div>
        </form>
      </PagePanel>

      <PagePanel :title="t.by_address" class="min-w-0 flex-[2_1_22rem]">
        <form
          class="flex flex-col gap-4"
          data-testid="address-form"
          @submit.prevent="connectByAddress"
        >
          <FormField
            v-model="addressForm.url"
            :label="t.address"
            name="url"
            required
            :error="addressForm.errors.url"
          />
          <p class="text-muted-foreground text-sm [&_code]:font-mono">
            <CodedText :text="t.address_help" />
          </p>
          <LabelledField id="account" v-slot="{ id }" :label="t.account">
            <NativeSelect :id="id" v-model="addressForm.account" name="account">
              <option value="">{{ t.no_account }}</option>
              <option v-for="account in accounts" :key="account.id" :value="account.id">
                {{ account.name }} ({{ account.host }})
              </option>
            </NativeSelect>
          </LabelledField>
          <div>
            <Button type="submit" :disabled="addressForm.processing">{{ t.connect }}</Button>
          </div>
        </form>
      </PagePanel>
    </div>
  </PageBody>
</template>
