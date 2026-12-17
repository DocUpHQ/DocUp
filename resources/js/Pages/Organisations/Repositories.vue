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
import { computed } from 'vue'
import CodedText from '../../Components/CodedText.vue'
import ConfirmButton from '../../Components/ConfirmButton.vue'
import FormField from '../../Components/FormField.vue'
import ScrollTable from '../../Components/ScrollTable.vue'
import { fill } from '../../messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  accounts: { type: Array, required: true },
  repositories: { type: Array, required: true },
  providers: { type: Array, required: true },
  browse: { type: Object, default: null },
  webhook: { type: Object, default: null },
  status: { type: String, default: null },

  // §8.1.7: false while this installation builds nothing.
  builds_enabled: { type: Boolean, required: true },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

const base = computed(() => `/o/${props.organisation.slug}`)
const page = computed(() => `${base.value}/repositories`)
const errors = computed(() => usePage().props.errors ?? {})

// A message chosen by a code. A code with no message shows as itself, so it is
// seen rather than left blank.
const message = (group, code) => props.t[group]?.[code] ?? code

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

function connectListed(repository) {
  router.post(
    page.value,
    { url: repository.url, provider_repo_id: repository.id, account: props.browse.account },
    { preserveScroll: true },
  )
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

  <main class="mx-auto max-w-4xl p-8">
    <p>
      <a :href="`${base}/projects`" class="text-sm underline">{{ t.projects }}</a>
    </p>
    <h1 class="mt-2 text-xl font-semibold">{{ t.heading }}</h1>
    <p class="mt-1 text-sm text-gray-600">{{ t.intro }}</p>

    <p
      v-if="!builds_enabled"
      class="mt-4 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
      role="note"
      data-testid="builds-off"
    >
      {{ t.builds_off }}
    </p>

    <p
      v-if="status"
      class="mt-4 rounded border border-green-300 bg-green-50 p-3 text-sm text-green-800"
      role="status"
      data-testid="status"
    >
      {{ message('statuses', status) }}
    </p>
    <p
      v-if="errors.webhook || errors.account"
      class="mt-4 text-sm text-red-700"
      role="alert"
      data-testid="refusal"
    >
      {{ errors.webhook || errors.account }}
    </p>

    <section
      v-if="webhook"
      class="mt-6 rounded border border-amber-400 p-4 text-sm"
      aria-labelledby="webhook-heading"
      data-testid="webhook-steps"
    >
      <h2 id="webhook-heading" class="text-lg font-semibold">
        {{ fill(t.manual_heading, { name: webhook.repository }) }}
      </h2>
      <p class="mt-1">{{ webhook.reason }}</p>
      <p class="mt-2">{{ t.manual_intro }}</p>
      <dl class="mt-2 space-y-2">
        <div>
          <dt class="font-medium">{{ t.manual_url }}</dt>
          <dd>
            <code class="break-all">{{ webhook.url }}</code>
          </dd>
        </div>
        <div>
          <dt class="font-medium">{{ t.manual_type }}</dt>
          <dd>
            <code>{{ webhook.content_type }}</code>
          </dd>
        </div>
        <div>
          <dt class="font-medium">{{ t.manual_events }}</dt>
          <dd v-if="webhook.events.length">
            <code>{{ webhook.events.join(', ') }}</code>
          </dd>
          <dd v-else>{{ t.manual_events_generic }}</dd>
        </div>
        <div>
          <dt class="font-medium">{{ t.manual_secret }}</dt>
          <dd v-if="webhook.secret">
            <code class="break-all" data-testid="webhook-secret">{{ webhook.secret }}</code>
            <p class="text-gray-600">{{ t.manual_secret_once }}</p>
          </dd>
          <dd v-else>{{ t.manual_secret_kept }}</dd>
        </div>
      </dl>
    </section>

    <section class="mt-8" aria-labelledby="connected-heading">
      <h2 id="connected-heading" class="text-lg font-semibold">{{ t.connected_heading }}</h2>
      <ScrollTable v-if="repositories.length" :label="t.connected_heading">
        <table class="mt-3 w-full text-left text-sm">
          <thead>
            <tr>
              <th scope="col">{{ t.repository }}</th>
              <th scope="col">{{ t.webhook }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="repository in repositories" :key="repository.id" class="align-top">
              <th scope="row" class="py-2 pr-4 font-normal break-all">{{ repository.name }}</th>
              <td class="space-x-2 py-2">
                <span>{{ message('webhook_states', repository.webhook_state) }}</span>
                <button
                  v-if="repository.webhook_state !== 'provisioned'"
                  type="button"
                  class="underline"
                  :aria-label="fill(t.set_up_named, { name: repository.name })"
                  @click="setUpWebhook(repository, false)"
                >
                  {{ t.set_up }}
                </button>
                <button
                  type="button"
                  class="underline"
                  :aria-label="fill(t.new_secret_named, { name: repository.name })"
                  @click="setUpWebhook(repository, true)"
                >
                  {{ t.new_secret }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>
      <p v-else class="mt-2 text-sm text-gray-600">{{ t.none_connected }}</p>
    </section>

    <section v-if="browse" class="mt-8" aria-labelledby="browse-heading" data-testid="browse">
      <h2 id="browse-heading" class="text-lg font-semibold">
        {{ fill(t.browse_heading, { name: browsed?.name ?? '' }) }}
      </h2>

      <!-- A plain GET form: the choice is in the address, so it can be reloaded. -->
      <form :action="page" method="get" class="mt-3 flex items-end gap-3 text-sm">
        <input type="hidden" name="account" :value="browse.account" />
        <label v-if="browse.owners" for="owner"
          >{{ t.owner }}
          <select
            id="owner"
            name="owner"
            :required="browse.needs_owner"
            class="mt-1 block rounded border border-gray-500 px-2 py-1"
          >
            <option value="">{{ browse.needs_owner ? t.choose_owner : t.all_owners }}</option>
            <option
              v-for="owner in browse.owners"
              :key="owner"
              :value="owner"
              :selected="owner === browse.owner"
            >
              {{ owner }}
            </option>
          </select>
        </label>
        <label v-else for="owner"
          >{{ t.owner }}
          <input
            id="owner"
            name="owner"
            :value="browse.owner"
            :required="browse.needs_owner"
            class="mt-1 block rounded border border-gray-500 px-2 py-1"
          />
        </label>
        <button type="submit" class="rounded bg-gray-900 px-3 py-1 text-white">{{ t.show }}</button>
      </form>

      <p v-if="browse.refusal" class="mt-3 text-sm" role="alert" data-testid="browse-refusal">
        {{ browse.refusal }}
      </p>
      <template v-else>
        <ScrollTable
          v-if="browse.repositories.length"
          :label="fill(t.browse_heading, { name: browsed?.name ?? '' })"
        >
          <table class="mt-3 w-full text-left text-sm">
            <tbody>
              <tr v-for="repository in browse.repositories" :key="repository.id" class="align-top">
                <th scope="row" class="py-2 pr-4 font-medium">
                  {{ repository.name }}
                  <span v-if="repository.description" class="block font-normal text-gray-600">{{
                    repository.description
                  }}</span>
                </th>
                <td class="py-2 pr-4">
                  {{ repository.private ? t.private : t.public
                  }}<template v-if="repository.archived">, {{ t.archived }}</template>
                </td>
                <td class="py-2">
                  <span v-if="repository.connected">{{ t.connected_already }}</span>
                  <button
                    v-else
                    type="button"
                    class="underline"
                    :aria-label="fill(t.connect_named, { name: repository.name })"
                    @click="connectListed(repository)"
                  >
                    {{ t.connect }}
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </ScrollTable>
        <p v-else class="mt-3 text-sm text-gray-600">{{ t.none_listed }}</p>
        <p v-if="browse.left_out" class="mt-2 text-sm text-gray-600" data-testid="left-out">
          {{ fill(t.left_out, { count: browse.left_out }) }}
        </p>
        <p v-if="browse.next" class="mt-2 text-sm">
          <a :href="nextPage" class="underline" data-testid="next-page">{{ t.next_page }}</a>
        </p>
      </template>
    </section>

    <section class="mt-8" aria-labelledby="address-heading">
      <h2 id="address-heading" class="text-lg font-semibold">{{ t.by_address }}</h2>
      <form
        class="mt-3 space-y-3 rounded border p-4"
        data-testid="address-form"
        @submit.prevent="connectByAddress"
      >
        <FormField
          v-model="addressForm.url"
          :label="t.address"
          name="url"
          required
          :error="addressForm.errors.url || errors.url"
        />
        <p class="text-sm text-gray-600"><CodedText :text="t.address_help" /></p>
        <div>
          <label for="account" class="block text-sm font-medium">{{ t.account }}</label>
          <select
            id="account"
            v-model="addressForm.account"
            name="account"
            class="mt-1 block w-full rounded border border-gray-500 px-3 py-2"
          >
            <option value="">{{ t.no_account }}</option>
            <option v-for="account in accounts" :key="account.id" :value="account.id">
              {{ account.name }} ({{ account.host }})
            </option>
          </select>
        </div>
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1 text-white"
          :disabled="addressForm.processing"
        >
          {{ t.connect }}
        </button>
      </form>
    </section>

    <section class="mt-8" aria-labelledby="accounts-heading">
      <h2 id="accounts-heading" class="text-lg font-semibold">{{ t.connections }}</h2>
      <p class="mt-1 text-sm text-gray-600">{{ t.connections_intro }}</p>

      <ul v-if="accounts.length" class="mt-3 divide-y text-sm">
        <li v-for="account in accounts" :key="account.id" class="space-x-3 py-2">
          <span class="font-medium">{{ account.name }}</span>
          <span class="text-gray-600">{{ account.host }}</span>
          <a
            v-if="account.can_browse"
            :href="`${page}?account=${account.id}`"
            :aria-label="fill(t.browse_named, { name: account.name })"
            class="underline"
            >{{ t.browse }}</a
          >
          <ConfirmButton
            class="text-red-700 underline"
            :label="t.remove"
            :question="fill(t.remove_question, { name: account.name })"
            :cancel="t.cancel"
            :aria-label="fill(t.remove_named, { name: account.name })"
            @confirm="removeAccount(account)"
          />
        </li>
      </ul>
      <p v-else class="mt-2 text-sm text-gray-600">{{ t.no_connections }}</p>

      <form
        class="mt-4 space-y-3 rounded border p-4"
        data-testid="account-form"
        @submit.prevent="addAccount"
      >
        <div>
          <label for="provider" class="block text-sm font-medium">{{ t.provider }}</label>
          <select
            id="provider"
            v-model="accountForm.provider"
            name="provider"
            aria-describedby="token-help"
            class="mt-1 block w-full rounded border border-gray-500 px-3 py-2"
          >
            <option v-for="p in providers" :key="p.id" :value="p.id">{{ p.name }}</option>
          </select>
        </div>
        <p id="token-help" class="text-sm text-gray-600">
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
          <p class="text-sm text-gray-600"><CodedText :text="t.host_help" /></p>
        </template>
        <FormField
          v-model="accountForm.name"
          :label="t.name"
          name="name"
          required
          maxlength="120"
          :error="accountForm.errors.name"
        />
        <FormField
          v-model="accountForm.token"
          :label="t.token"
          name="token"
          type="password"
          autocomplete="off"
          required
          :error="accountForm.errors.token"
        />
        <FormField
          v-model="accountForm.username"
          :label="t.username"
          name="username"
          autocomplete="off"
          :error="accountForm.errors.username"
        />
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1 text-white"
          :disabled="accountForm.processing"
        >
          {{ t.add_connection }}
        </button>
      </form>
    </section>
  </main>
</template>
