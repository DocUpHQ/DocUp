<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The project's Access screen (§8.12; RM-2 C-01, RM-22 O-01):
  bindings with their probe and human test login, the reader policy and its
  rules, and share links and reader tokens.

  🛑 Every refusal the server returns is shown with its reason code
  (`binding.transition_not_permitted`, `requirement.malformed`, …), because a
  refusal the operator cannot read is one they work around.

  🛑 SPEC 8.12.19: "A zero-rule policy MUST deny with a red banner" — painted
  from the policy the server sent, never decided here. And a degraded binding
  is offered a probe, never a way to make the project public.

  🛑 A share-link secret is shown once: the server flashes it for the one page
  view that follows the issue.
-->
<script setup>
import { Head, useForm, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { fieldError, fill, refusalLang } from '../../messages.js'
import FieldError from '../../Components/FieldError.vue'
import ProjectNav from '../../Components/ProjectNav.vue'
import ConfirmButton from '../../Components/ConfirmButton.vue'
import ScrollTable from '../../Components/ScrollTable.vue'

const props = defineProps({
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },
  nav: { type: Object, required: true },
  bindings: { type: Array, required: true },
  policy: { type: Object, default: null },
  requirementChoices: { type: Array, required: true },
  shareLinks: { type: Array, required: true },
  issuedSecret: { type: Object, default: null },
  status: { type: String, default: null },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

const base = computed(() => `/o/${props.organisation.slug}/projects/${props.project.slug}/access`)
const errors = computed(() => usePage().props.errors ?? {})
const statusFromQuery = new URLSearchParams(window.location.search).get('status')

// §9.5.2: a status arrives as a code; the reader sees its message. A code
// with no message, such as one typed into the query string, shows as itself.
const statusText = computed(() => {
  const code = props.status || statusFromQuery
  const messages = typeof props.t.statuses === 'object' ? props.t.statuses : {}
  return code ? (messages[code] ?? code) : null
})

const bindingForm = useForm({
  type: 'oidc',
  name: '',
  issuer: '',
  client_id: '',
  client_secret: '',
  provisioning: 'create_reader',
  config: '',
  shareable: false,
})
const ruleForm = useForm({
  label: '',
  effect: 'allow',
  requirement: JSON.stringify(props.requirementChoices[0]?.requirement ?? { leaf: 'public' }),
  versions: '',
  paths: '',
})
const shareForm = useForm({
  binding_id: '',
  kind: 'shared_link',
  label: '',
  expires_at: '',
  max_uses: '',
  password: '',
})
const choice = ref(0)

const shareBindings = computed(() =>
  props.bindings.filter((b) => b.type === 'shared_link' || b.type === 'reader_token'),
)

function chooseRequirement(index) {
  choice.value = index
  ruleForm.requirement = JSON.stringify(props.requirementChoices[index].requirement)
}

function createBinding() {
  bindingForm.post(`${base.value}/bindings`, {
    preserveScroll: true,
    onSuccess: () => bindingForm.reset(),
  })
}

function transition(binding, state) {
  router.patch(`${base.value}/bindings/${binding.id}`, { state }, { preserveScroll: true })
}

function probe(binding) {
  router.post(`${base.value}/bindings/${binding.id}/probe`, {}, { preserveScroll: true })
}

function testLogin(binding) {
  router.post(`${base.value}/bindings/${binding.id}/test-login`)
}

// A credential driver's test login: a credential issued on the binding (and
// its password), checked by the driver's own code on the server.
const credentialTest = useForm({ credential: '', password: '' })
const testing = ref(null)

function testWithCredential(binding) {
  credentialTest.post(`${base.value}/bindings/${binding.id}/test-login`, {
    preserveScroll: true,
    onFinish: () => credentialTest.reset(),
    onSuccess: () => {
      testing.value = null
    },
  })
}

function removeBinding(binding) {
  router.delete(`${base.value}/bindings/${binding.id}`, { preserveScroll: true })
}

function createPolicy() {
  router.post(`${base.value}/policy`, {}, { preserveScroll: true })
}

function addRule() {
  ruleForm.post(`${base.value}/policy/rules`, {
    preserveScroll: true,
    onSuccess: () => ruleForm.reset('label', 'versions', 'paths'),
  })
}

function removeRule(rule) {
  router.delete(`${base.value}/policy/rules/${rule.id}`, { preserveScroll: true })
}

function issue() {
  shareForm.post(`${base.value}/share-links`, {
    preserveScroll: true,
    onFinish: () => shareForm.reset('password'),
  })
}

function revoke(link) {
  router.delete(`${base.value}/share-links/${link.id}`, { preserveScroll: true })
}

const nextStates = {
  draft: ['verifying'],
  verifying: ['active', 'draft', 'disabled'],
  active: ['disabled'],
  degraded: ['verifying', 'disabled'],
  disabled: ['draft'],
}
</script>

<template>
  <Head :title="fill(t.title, { project: project.name })" />

  <ProjectNav :nav="nav" />

  <main class="mx-auto max-w-4xl p-8">
    <h1 class="text-xl font-semibold">{{ fill(t.title, { project: project.name }) }}</h1>
    <p class="mt-1 text-sm text-gray-600">{{ t.intro }}</p>

    <p
      v-if="statusText"
      class="mt-4 rounded border border-green-300 bg-green-50 p-3 text-sm text-green-800"
      role="status"
      data-testid="access-status"
    >
      {{ statusText }}
    </p>

    <!-- Bindings -->
    <section class="mt-8" aria-labelledby="bindings-heading">
      <h2 id="bindings-heading" class="text-lg font-semibold">{{ t.bindings_heading }}</h2>
      <p
        v-if="errors.binding"
        :lang="refusalLang(errors.binding)"
        class="mt-2 text-sm text-red-700"
        role="alert"
        data-testid="binding-error"
      >
        {{ errors.binding }}
      </p>

      <ScrollTable v-if="bindings.length" :label="t.bindings_heading">
        <table class="mt-3 w-full text-left text-sm">
          <thead>
            <tr>
              <th scope="col">{{ t.col_name }}</th>
              <th scope="col">{{ t.type }}</th>
              <th scope="col">{{ t.col_state }}</th>
              <th scope="col">{{ t.probe }}</th>
              <th scope="col">{{ t.col_verified }}</th>
              <th scope="col"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="binding in bindings" :key="binding.id" :data-binding="binding.name">
              <td>{{ binding.name }}</td>
              <td>{{ binding.type }}</td>
              <td :data-testid="`binding-state-${binding.name}`">{{ binding.state }}</td>
              <td>
                {{
                  binding.probe?.passed === true
                    ? t.probe_passed
                    : binding.probe?.passed === false
                      ? t.probe_failed
                      : '—'
                }}
              </td>
              <td>{{ binding.verified_at ? t.yes : t.no }}</td>
              <td class="space-x-2 whitespace-nowrap">
                <button type="button" class="underline" @click="probe(binding)">
                  {{ t.probe }}
                </button>
                <button
                  v-if="binding.type === 'oidc' && binding.state === 'verifying'"
                  type="button"
                  class="underline"
                  :data-testid="`test-login-${binding.name}`"
                  @click="testLogin(binding)"
                >
                  {{ t.test_login }}
                </button>
                <button
                  v-if="
                    ['shared_link', 'reader_token', 'password'].includes(binding.type) &&
                    binding.state === 'verifying'
                  "
                  type="button"
                  class="underline"
                  :data-testid="`test-login-${binding.name}`"
                  @click="testing = binding.id"
                >
                  {{ t.test_login }}
                </button>
                <button
                  v-for="next in nextStates[binding.state] ?? []"
                  :key="next"
                  type="button"
                  class="underline"
                  :data-testid="`transition-${binding.name}-${next}`"
                  @click="transition(binding, next)"
                >
                  {{ next }}
                </button>
                <ConfirmButton
                  class="text-red-700 underline"
                  :label="t.delete"
                  :question="fill(t.delete_binding_question, { name: binding.name })"
                  :cancel="t.cancel"
                  :data-testid="`delete-binding-${binding.name}`"
                  @confirm="removeBinding(binding)"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>
      <p v-else class="mt-2 text-sm text-gray-600">{{ t.no_bindings }}</p>

      <form
        v-for="binding in bindings.filter((b) => b.id === testing)"
        :key="`test-${binding.id}`"
        class="mt-3 flex flex-wrap items-end gap-3 rounded border border-blue-300 p-3 text-sm"
        data-testid="credential-test-form"
        @submit.prevent="testWithCredential(binding)"
      >
        <p class="w-full">
          {{ fill(t.test_intro, { binding: binding.name }) }}
        </p>
        <div v-if="binding.type !== 'password'">
          <label
            >{{ t.credential }}
            <input
              v-model="credentialTest.credential"
              v-bind="fieldError('test-credential-error', credentialTest.errors.credential)"
              name="credential"
              autocomplete="off"
              class="mt-1 block rounded border px-2 py-1 font-mono"
            /> </label
          ><FieldError id="test-credential-error" :message="credentialTest.errors.credential" />
        </div>
        <div>
          <label
            >{{ t.password }}
            <input
              v-model="credentialTest.password"
              v-bind="fieldError('test-password-error', credentialTest.errors.password)"
              name="password"
              type="password"
              autocomplete="off"
              class="mt-1 block rounded border px-2 py-1"
            /> </label
          ><FieldError id="test-password-error" :message="credentialTest.errors.password" />
        </div>
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1 text-white"
          :disabled="credentialTest.processing"
        >
          {{ t.test }}
        </button>
      </form>

      <form
        class="mt-4 grid grid-cols-2 gap-3 rounded border p-4 text-sm"
        data-testid="binding-form"
        @submit.prevent="createBinding"
      >
        <div>
          <label
            >{{ t.type }}
            <select
              v-model="bindingForm.type"
              v-bind="fieldError('binding-type-error', bindingForm.errors.type)"
              name="type"
              class="mt-1 block w-full rounded border px-2 py-1"
            >
              <option value="oidc">{{ t.oidc }}</option>
              <option value="shared_link">{{ t.share_link }}</option>
              <option value="reader_token">{{ t.reader_token }}</option>
              <option value="password">{{ t.password }}</option>
            </select> </label
          ><FieldError id="binding-type-error" :message="bindingForm.errors.type" />
        </div>
        <div>
          <label
            >{{ t.col_name }}
            <input
              v-model="bindingForm.name"
              v-bind="fieldError('binding-name-error', bindingForm.errors.name)"
              name="name"
              required
              class="mt-1 block w-full rounded border px-2 py-1" /></label
          ><FieldError id="binding-name-error" :message="bindingForm.errors.name" />
        </div>
        <template v-if="bindingForm.type === 'oidc'">
          <div>
            <label
              >{{ t.issuer }}
              <input
                v-model="bindingForm.issuer"
                v-bind="fieldError('binding-issuer-error', bindingForm.errors.issuer)"
                name="issuer"
                type="url"
                class="mt-1 block w-full rounded border px-2 py-1" /></label
            ><FieldError id="binding-issuer-error" :message="bindingForm.errors.issuer" />
          </div>
          <div>
            <label
              >{{ t.client_id }}
              <input
                v-model="bindingForm.client_id"
                v-bind="fieldError('binding-client-id-error', bindingForm.errors.client_id)"
                name="client_id"
                class="mt-1 block w-full rounded border px-2 py-1" /></label
            ><FieldError id="binding-client-id-error" :message="bindingForm.errors.client_id" />
          </div>
          <div>
            <label
              >{{ t.client_secret }}
              <input
                v-model="bindingForm.client_secret"
                v-bind="fieldError('binding-client-secret-error', bindingForm.errors.client_secret)"
                name="client_secret"
                type="password"
                autocomplete="off"
                class="mt-1 block w-full rounded border px-2 py-1" /></label
            ><FieldError
              id="binding-client-secret-error"
              :message="bindingForm.errors.client_secret"
            />
          </div>
          <div>
            <label
              >{{ t.provisioning }}
              <select
                v-model="bindingForm.provisioning"
                v-bind="fieldError('binding-provisioning-error', bindingForm.errors.provisioning)"
                name="provisioning"
                class="mt-1 block w-full rounded border px-2 py-1"
              >
                <option value="create_reader">{{ t.create_readers }}</option>
                <option value="existing_only">{{ t.existing_only }}</option>
              </select> </label
            ><FieldError
              id="binding-provisioning-error"
              :message="bindingForm.errors.provisioning"
            />
          </div>
        </template>
        <div class="col-span-2">
          <label
            >{{ t.other_config }}
            <textarea
              v-model="bindingForm.config"
              v-bind="fieldError('binding-config-error', bindingForm.errors.config)"
              name="config"
              rows="2"
              class="mt-1 block w-full rounded border px-2 py-1 font-mono"
            ></textarea></label
          ><FieldError id="binding-config-error" :message="bindingForm.errors.config" />
        </div>
        <label class="flex items-center gap-2"
          ><input v-model="bindingForm.shareable" type="checkbox" name="shareable" />
          {{ t.shareable }}</label
        >
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1 text-white"
          :disabled="bindingForm.processing"
        >
          {{ t.create_binding }}
        </button>
      </form>
    </section>

    <!-- Policy -->
    <section class="mt-10" aria-labelledby="policy-heading">
      <h2 id="policy-heading" class="text-lg font-semibold">{{ t.reader_policy }}</h2>
      <p
        v-if="errors.policy"
        :lang="refusalLang(errors.policy)"
        class="mt-2 text-sm text-red-700"
        role="alert"
        data-testid="policy-error"
      >
        {{ errors.policy }}
      </p>

      <div v-if="!policy" class="mt-2 text-sm">
        <p class="text-gray-600">
          {{ fill(t.no_policy, { visibility: project.visibility }) }}
        </p>
        <button
          type="button"
          class="mt-2 rounded bg-gray-900 px-3 py-1 text-white"
          data-testid="create-policy"
          @click="createPolicy"
        >
          {{ t.create_policy }}
        </button>
      </div>

      <template v-else>
        <div
          v-if="policy.rules.length === 0"
          class="mt-3 rounded border-2 border-red-600 bg-red-50 p-3 text-sm font-semibold text-red-800"
          role="alert"
          data-testid="zero-rule-banner"
        >
          {{ t.zero_rules }}
        </div>

        <p
          v-if="errors.rule"
          :lang="refusalLang(errors.rule)"
          class="mt-2 text-sm text-red-700"
          role="alert"
          data-testid="rule-error"
        >
          {{ errors.rule }}
        </p>

        <ol v-if="policy.rules.length" class="mt-3 list-decimal pl-6 text-sm">
          <li v-for="rule in policy.rules" :key="rule.id" :data-rule="rule.label">
            <strong>{{ rule.effect }}</strong> — {{ rule.label }}
            <code class="ml-2 text-xs">{{ JSON.stringify(rule.requirement) }}</code>
            <ConfirmButton
              class="ml-2 text-red-700 underline"
              :label="t.remove"
              :question="
                fill(rule.effect === 'deny' ? t.remove_deny_question : t.remove_allow_question, {
                  name: rule.label,
                })
              "
              :cancel="t.cancel"
              :data-testid="`remove-rule-${rule.label}`"
              @confirm="removeRule(rule)"
            />
          </li>
        </ol>

        <form
          class="mt-4 grid grid-cols-2 gap-3 rounded border p-4 text-sm"
          data-testid="rule-form"
          @submit.prevent="addRule"
        >
          <div>
            <label
              >{{ t.label }}
              <input
                v-model="ruleForm.label"
                v-bind="fieldError('rule-label-error', ruleForm.errors.label)"
                name="label"
                required
                class="mt-1 block w-full rounded border px-2 py-1" /></label
            ><FieldError id="rule-label-error" :message="ruleForm.errors.label" />
          </div>
          <div>
            <label
              >{{ t.effect }}
              <select
                v-model="ruleForm.effect"
                v-bind="fieldError('rule-effect-error', ruleForm.errors.effect)"
                name="effect"
                class="mt-1 block w-full rounded border px-2 py-1"
              >
                <option value="allow">{{ t.allow }}</option>
                <option value="deny">{{ t.deny }}</option>
              </select> </label
            ><FieldError id="rule-effect-error" :message="ruleForm.errors.effect" />
          </div>
          <label class="col-span-2"
            >{{ t.who }}
            <select
              :value="choice"
              class="mt-1 block w-full rounded border px-2 py-1"
              data-testid="requirement-choice"
              @change="chooseRequirement(Number($event.target.value))"
            >
              <option v-for="(c, index) in requirementChoices" :key="index" :value="index">
                {{ c.label }}
              </option>
            </select>
          </label>
          <div class="col-span-2">
            <label
              >{{ t.requirement }}
              <textarea
                v-model="ruleForm.requirement"
                v-bind="fieldError('rule-requirement-error', ruleForm.errors.requirement)"
                name="requirement"
                rows="2"
                class="mt-1 block w-full rounded border px-2 py-1 font-mono"
              ></textarea></label
            ><FieldError id="rule-requirement-error" :message="ruleForm.errors.requirement" />
          </div>
          <div>
            <label
              >{{ t.versions }}
              <input
                v-model="ruleForm.versions"
                v-bind="fieldError('rule-versions-error', ruleForm.errors.versions)"
                name="versions"
                class="mt-1 block w-full rounded border px-2 py-1" /></label
            ><FieldError id="rule-versions-error" :message="ruleForm.errors.versions" />
          </div>
          <div>
            <label
              >{{ t.paths }}
              <input
                v-model="ruleForm.paths"
                v-bind="fieldError('rule-paths-error', ruleForm.errors.paths)"
                name="paths"
                class="mt-1 block w-full rounded border px-2 py-1" /></label
            ><FieldError id="rule-paths-error" :message="ruleForm.errors.paths" />
          </div>
          <button
            type="submit"
            class="rounded bg-gray-900 px-3 py-1 text-white"
            :disabled="ruleForm.processing"
          >
            {{ t.add_rule }}
          </button>
        </form>
      </template>
    </section>

    <!-- Share links and reader tokens -->
    <section class="mt-10" aria-labelledby="share-heading">
      <h2 id="share-heading" class="text-lg font-semibold">{{ t.share_heading }}</h2>

      <div
        v-if="issuedSecret"
        class="mt-3 rounded border border-amber-400 bg-amber-50 p-3 text-sm"
        role="status"
        data-testid="issued-secret"
      >
        <p class="font-semibold">{{ t.copy_now }}</p>
        <p class="mt-1 break-all font-mono">{{ issuedSecret.url ?? issuedSecret.secret }}</p>
      </div>

      <p
        v-if="errors.share"
        :lang="refusalLang(errors.share)"
        class="mt-2 text-sm text-red-700"
        role="alert"
        data-testid="share-error"
      >
        {{ errors.share }}
      </p>

      <ScrollTable v-if="shareLinks.length" :label="t.share_heading">
        <table class="mt-3 w-full text-left text-sm">
          <thead>
            <tr>
              <th scope="col">{{ t.label }}</th>
              <th scope="col">{{ t.kind }}</th>
              <th scope="col">{{ t.expires }}</th>
              <th scope="col">{{ t.uses }}</th>
              <th scope="col">{{ t.col_status }}</th>
              <th scope="col"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="link in shareLinks" :key="link.id" :data-share="link.label">
              <td>{{ link.label }}</td>
              <td>{{ link.kind }}</td>
              <td>{{ link.expires_at ?? '—' }}</td>
              <td>
                {{ link.uses }}<template v-if="link.max_uses"> / {{ link.max_uses }}</template>
              </td>
              <td>{{ link.revoked_at ? t.revoked : t.live }}</td>
              <td>
                <ConfirmButton
                  v-if="!link.revoked_at"
                  class="text-red-700 underline"
                  :label="t.revoke"
                  :question="fill(t.revoke_question, { name: link.label })"
                  :cancel="t.cancel"
                  :data-testid="`revoke-${link.label}`"
                  @confirm="revoke(link)"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>

      <form
        v-if="shareBindings.length"
        class="mt-4 grid grid-cols-2 gap-3 rounded border p-4 text-sm"
        data-testid="share-form"
        @submit.prevent="issue"
      >
        <div>
          <label
            >{{ t.binding }}
            <select
              v-model="shareForm.binding_id"
              v-bind="fieldError('share-binding-id-error', shareForm.errors.binding_id)"
              name="binding_id"
              required
              class="mt-1 block w-full rounded border px-2 py-1"
            >
              <option v-for="b in shareBindings" :key="b.id" :value="b.id">{{ b.name }}</option>
            </select> </label
          ><FieldError id="share-binding-id-error" :message="shareForm.errors.binding_id" />
        </div>
        <div>
          <label
            >{{ t.kind }}
            <select
              v-model="shareForm.kind"
              v-bind="fieldError('share-kind-error', shareForm.errors.kind)"
              name="kind"
              class="mt-1 block w-full rounded border px-2 py-1"
            >
              <option value="shared_link">{{ t.share_link }}</option>
              <option value="reader_token">{{ t.reader_token }}</option>
            </select> </label
          ><FieldError id="share-kind-error" :message="shareForm.errors.kind" />
        </div>
        <div>
          <label
            >{{ t.label }}
            <input
              v-model="shareForm.label"
              v-bind="fieldError('share-label-error', shareForm.errors.label)"
              name="label"
              required
              class="mt-1 block w-full rounded border px-2 py-1" /></label
          ><FieldError id="share-label-error" :message="shareForm.errors.label" />
        </div>
        <div>
          <label
            >{{ t.expires }}
            <input
              v-model="shareForm.expires_at"
              v-bind="fieldError('share-expires-at-error', shareForm.errors.expires_at)"
              name="expires_at"
              type="datetime-local"
              class="mt-1 block w-full rounded border px-2 py-1" /></label
          ><FieldError id="share-expires-at-error" :message="shareForm.errors.expires_at" />
        </div>
        <div>
          <label
            >{{ t.max_uses }}
            <input
              v-model="shareForm.max_uses"
              v-bind="fieldError('share-max-uses-error', shareForm.errors.max_uses)"
              name="max_uses"
              type="number"
              min="1"
              class="mt-1 block w-full rounded border px-2 py-1" /></label
          ><FieldError id="share-max-uses-error" :message="shareForm.errors.max_uses" />
        </div>
        <div>
          <label
            >{{ t.password_optional }}
            <input
              v-model="shareForm.password"
              v-bind="fieldError('share-password-error', shareForm.errors.password)"
              name="password"
              type="password"
              autocomplete="new-password"
              class="mt-1 block w-full rounded border px-2 py-1" /></label
          ><FieldError id="share-password-error" :message="shareForm.errors.password" />
        </div>
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1 text-white"
          :disabled="shareForm.processing"
        >
          {{ t.issue }}
        </button>
      </form>
      <p v-else class="mt-2 text-sm text-gray-600">
        {{ t.no_share_bindings }}
      </p>
    </section>
  </main>
</template>
