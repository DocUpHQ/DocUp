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
import CheckField from '@/Components/CheckField.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Checkbox } from '@/Components/ui/checkbox'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { Textarea } from '@/Components/ui/textarea'
import { fill, refusalLang } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },
  nav: { type: Object, required: true },
  bindings: { type: Array, required: true },
  // RM-411: the installation's and the organisation's methods that also serve this project.
  inheritedBindings: { type: Array, default: () => [] },
  policy: { type: Object, default: null },
  requirementChoices: { type: Array, required: true },
  shareLinks: { type: Array, required: true },
  status: { type: String, default: null },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

// 🛑 RM-694 (§8.13.6): from flash data, which Inertia keeps out of history, so Back never shows it again.
const issuedSecret = computed(() => usePage().flash?.issuedSecret ?? null)

const base = computed(() => `/o/${props.organisation.slug}/projects/${props.project.slug}/access`)
const errors = computed(() => usePage().props.errors ?? {})
const statusFromQuery = readStatusOnce()

/*
 * The status a redirect put in the address, read once and then taken out of
 * it, so a reload or a shared link does not announce it again (RM-705).
 */
function readStatusOnce() {
  const url = new URL(window.location.href)
  const code = url.searchParams.get('status')

  if (code !== null) {
    url.searchParams.delete('status')
    window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash)
  }

  return code
}

/*
 * §9.5.2: a status arrives as a code; the reader sees its message. 🛑 Only a
 * code this page has a message for is shown (RM-705): any text typed into
 * `?status=` was shown, styled as success, on a page about who may read.
 * A failed probe or test login is a refusal, so it is danger and an alert.
 */
const notice = computed(() => {
  const code = props.status || statusFromQuery
  const messages = typeof props.t.statuses === 'object' ? props.t.statuses : {}

  if (!code || typeof messages[code] !== 'string') return null

  const failed = code.endsWith('-failed')

  return {
    text: messages[code],
    tone: failed ? 'danger' : 'success',
    role: failed ? 'alert' : 'status',
  }
})

const bindingForm = useForm({
  type: 'oidc',
  name: '',
  issuer: '',
  client_id: '',
  client_secret: '',
  provisioning: 'create_reader',
  // RM-370: a password binding's shared password, sent once and stored only as a hash.
  password: '',
  password_confirmation: '',
  config: '',
  shareable: false,
})

// RM-371: exactly the OIDC driver's three modes, in the order they let more in.
const PROVISIONING_MODES = ['disabled', 'create_reader', 'create_reader_and_map_groups']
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
  // SPEC 8.24.8: a reader token reaches the MCP endpoint only when this is chosen.
  for_agents: false,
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
    // A password is never kept in the page longer than one attempt.
    onFinish: () => bindingForm.reset('password', 'password_confirmation'),
  })
}

// RM-373: every reader session on the project, ended now.
function signReadersOut() {
  router.post(`${base.value}/reader-sessions/revoke`, {}, { preserveScroll: true })
}

// RM-370: a new shared password for a password binding.
const passwordForm = useForm({ password: '', password_confirmation: '' })
const changingPassword = ref(null)

function changePassword(binding) {
  passwordForm.put(`${base.value}/bindings/${binding.id}/password`, {
    preserveScroll: true,
    onSuccess: () => (changingPassword.value = null),
    onFinish: () => passwordForm.reset(),
  })
}

function transition(binding, state) {
  router.patch(`${base.value}/bindings/${binding.id}`, { state }, { preserveScroll: true })
}

function probe(binding) {
  router.post(`${base.value}/bindings/${binding.id}/probe`, {}, { preserveScroll: true })
}

// These are tested with something typed here. Every other method is tested by a
// sign-in somewhere else, or by the request itself (RM-437).
function presentsACredential(binding) {
  return ['shared_link', 'reader_token', 'password'].includes(binding.type)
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
  if (shareForm.kind !== 'shared_link' && !shareForm.for_agents) shareForm.max_uses = ''
  // RM-703: the field is local time, and the server reads UTC, so the
  // expiry is sent as an absolute time; it lasted hours too long or short.
  shareForm
    .transform((data) => ({
      ...data,
      expires_at: data.expires_at ? new Date(data.expires_at).toISOString() : '',
    }))
    .post(`${base.value}/share-links`, {
      preserveScroll: true,
      onFinish: () => shareForm.reset('password'),
    })
}

/** An instant in the reader's own time zone (RM-703); the server's text when it is not one. */
function localTime(value) {
  const instant = new Date(value)

  return Number.isNaN(instant.getTime()) ? value : instant.toLocaleString()
}

function revoke(link) {
  router.delete(`${base.value}/share-links/${link.id}`, { preserveScroll: true })
}

/*
 * How a binding's state looks. The word is the server's own identifier for
 * the state, shown as it is stored, so the screen and an audit entry agree.
 */
const STATE_TONES = { active: 'success', verifying: 'info', degraded: 'warning' }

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

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.heading" :intro="t.intro" />

    <PageNotice v-if="notice" :tone="notice.tone" :role="notice.role" data-testid="access-status">{{
      notice.text
    }}</PageNotice>

    <!-- Bindings -->
    <PagePanel :title="t.bindings_heading" flush>
      <div v-if="errors.binding" class="border-b p-5">
        <PageNotice
          :lang="refusalLang(errors.binding)"
          tone="danger"
          role="alert"
          data-testid="binding-error"
        >
          {{ errors.binding }}
        </PageNotice>
      </div>

      <Table v-if="bindings.length" :label="t.bindings_heading" class="min-w-[52rem]">
        <thead>
          <tr>
            <th scope="col">{{ t.col_name }}</th>
            <th scope="col">{{ t.type }}</th>
            <th scope="col">{{ t.col_state }}</th>
            <th scope="col">{{ t.probe }}</th>
            <th scope="col">{{ t.col_verified }}</th>
            <th scope="col">
              <span class="sr-only">{{ t.col_actions }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="binding in bindings" :key="binding.id" :data-binding="binding.name">
            <th scope="row" class="break-words">
              {{ binding.name }}
              <span
                v-if="binding.callback_url"
                class="text-muted-foreground block text-xs font-normal"
                :data-testid="`callback-${binding.name}`"
              >
                {{ t.callback_url }}
                <code class="font-mono break-all">{{ binding.callback_url }}</code>
              </span>
            </th>
            <td>
              <code class="font-mono">{{ binding.type }}</code>
            </td>
            <td>
              <StatusBadge
                :tone="STATE_TONES[binding.state] ?? 'neutral'"
                :data-testid="`binding-state-${binding.name}`"
              >
                {{ binding.state }}
              </StatusBadge>
            </td>
            <td>
              <StatusBadge v-if="binding.probe?.passed === true" tone="success">
                {{ t.probe_passed }}
              </StatusBadge>
              <StatusBadge v-else-if="binding.probe?.passed === false" tone="danger">
                {{ t.probe_failed }}
              </StatusBadge>
              <template v-else>—</template>
            </td>
            <td>{{ binding.verified_at ? t.yes : t.no }}</td>
            <td>
              <span class="flex flex-wrap justify-end gap-2">
                <Button type="button" variant="outline" size="sm" @click="probe(binding)">
                  {{ t.probe }}
                </Button>
                <Button
                  v-if="!presentsACredential(binding) && binding.state === 'verifying'"
                  type="button"
                  variant="outline"
                  size="sm"
                  :data-testid="`test-login-${binding.name}`"
                  @click="testLogin(binding)"
                >
                  {{ t.test_login }}
                </Button>
                <Button
                  v-if="presentsACredential(binding) && binding.state === 'verifying'"
                  type="button"
                  variant="outline"
                  size="sm"
                  :data-testid="`test-login-${binding.name}`"
                  @click="testing = binding.id"
                >
                  {{ t.test_login }}
                </Button>
                <Button
                  v-if="binding.type === 'password'"
                  type="button"
                  variant="outline"
                  size="sm"
                  :data-testid="`change-password-${binding.name}`"
                  @click="changingPassword = binding.id"
                >
                  {{ t.change_password }}
                </Button>
                <Button
                  v-for="next in nextStates[binding.state] ?? []"
                  :key="next"
                  type="button"
                  variant="outline"
                  size="sm"
                  class="font-mono"
                  :data-testid="`transition-${binding.name}-${next}`"
                  @click="transition(binding, next)"
                >
                  {{ next }}
                </Button>
                <ConfirmButton
                  :label="t.delete"
                  :question="fill(t.delete_binding_question, { name: binding.name })"
                  :cancel="t.cancel"
                  :data-testid="`delete-binding-${binding.name}`"
                  @confirm="removeBinding(binding)"
                />
              </span>
            </td>
          </tr>
        </tbody>
      </Table>
      <p v-else class="text-muted-foreground p-5 text-sm">{{ t.no_bindings }}</p>

      <form
        v-for="binding in bindings.filter((b) => b.id === testing)"
        :key="`test-${binding.id}`"
        class="bg-primary-subtle flex flex-wrap items-end gap-4 border-t p-5 text-sm"
        data-testid="credential-test-form"
        @submit.prevent="testWithCredential(binding)"
      >
        <p class="w-full">
          {{ fill(t.test_intro, { binding: binding.name }) }}
        </p>
        <LabelledField
          v-if="binding.type !== 'password'"
          v-slot="{ field }"
          :label="t.credential"
          :error="credentialTest.errors.credential"
          error-id="test-credential-error"
          class="min-w-0 flex-[1_1_14rem]"
        >
          <Input
            v-bind="field"
            v-model="credentialTest.credential"
            name="credential"
            autocomplete="off"
            data-1p-ignore
            data-lpignore="true"
            data-bwignore
            class="bg-card font-mono"
          />
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.password"
          :error="credentialTest.errors.password"
          error-id="test-password-error"
          class="min-w-0 flex-[1_1_14rem]"
        >
          <Input
            v-bind="field"
            v-model="credentialTest.password"
            name="password"
            type="password"
            autocomplete="new-password"
            data-1p-ignore
            data-lpignore="true"
            data-bwignore
            class="bg-card"
          />
        </LabelledField>
        <Button type="submit" :disabled="credentialTest.processing">{{ t.test }}</Button>
      </form>

      <form
        v-for="binding in bindings.filter((b) => b.id === changingPassword)"
        :key="`password-${binding.id}`"
        class="bg-primary-subtle flex flex-wrap items-end gap-4 border-t p-5 text-sm"
        data-testid="change-password-form"
        @submit.prevent="changePassword(binding)"
      >
        <p class="w-full">{{ fill(t.change_password_intro, { binding: binding.name }) }}</p>
        <LabelledField
          v-slot="{ field }"
          :label="t.new_password"
          :help="t.password_rules"
          :error="passwordForm.errors.password"
          error-id="change-password-error"
          class="min-w-0 flex-[1_1_14rem]"
        >
          <Input
            v-bind="field"
            v-model="passwordForm.password"
            name="password"
            type="password"
            autocomplete="new-password"
            required
            data-1p-ignore
            data-lpignore="true"
            data-bwignore
            class="bg-card"
          />
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.confirm_password"
          error-id="change-password-confirmation-error"
          class="min-w-0 flex-[1_1_14rem]"
        >
          <Input
            v-bind="field"
            v-model="passwordForm.password_confirmation"
            name="password_confirmation"
            type="password"
            autocomplete="new-password"
            required
            data-1p-ignore
            data-lpignore="true"
            data-bwignore
            class="bg-card"
          />
        </LabelledField>
        <Button type="submit" :disabled="passwordForm.processing">{{ t.save_password }}</Button>
      </form>

      <form
        class="grid gap-4 border-t p-5 sm:grid-cols-2"
        data-testid="binding-form"
        @submit.prevent="createBinding"
      >
        <LabelledField
          v-slot="{ field }"
          :label="t.type"
          :error="bindingForm.errors.type"
          error-id="binding-type-error"
        >
          <NativeSelect v-bind="field" v-model="bindingForm.type" name="type">
            <option value="oidc">{{ t.oidc }}</option>
            <option value="shared_link">{{ t.share_link }}</option>
            <option value="reader_token">{{ t.reader_token }}</option>
            <option value="password">{{ t.password }}</option>
          </NativeSelect>
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.col_name"
          :error="bindingForm.errors.name"
          error-id="binding-name-error"
        >
          <Input v-bind="field" v-model="bindingForm.name" name="name" required />
        </LabelledField>
        <template v-if="bindingForm.type === 'oidc'">
          <LabelledField
            v-slot="{ field }"
            :label="t.issuer"
            :error="bindingForm.errors.issuer"
            error-id="binding-issuer-error"
          >
            <Input v-bind="field" v-model="bindingForm.issuer" name="issuer" type="url" />
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.client_id"
            :error="bindingForm.errors.client_id"
            error-id="binding-client-id-error"
          >
            <!--
              RM-348: the identity provider's credentials, never the person's
              own. Chrome ignores autocomplete="off" beside a password field
              and filled in the dashboard sign-in; "new-password" is the value
              it honours. The data-* attributes ask password managers to leave
              the fields alone.
            -->
            <Input
              v-bind="field"
              v-model="bindingForm.client_id"
              name="client_id"
              autocomplete="off"
              data-1p-ignore
              data-lpignore="true"
              data-bwignore
            />
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.client_secret"
            :error="bindingForm.errors.client_secret"
            error-id="binding-client-secret-error"
          >
            <Input
              v-bind="field"
              v-model="bindingForm.client_secret"
              name="client_secret"
              type="password"
              autocomplete="new-password"
              data-1p-ignore
              data-lpignore="true"
              data-bwignore
            />
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.provisioning"
            :error="bindingForm.errors.provisioning"
            error-id="binding-provisioning-error"
          >
            <NativeSelect v-bind="field" v-model="bindingForm.provisioning" name="provisioning">
              <option v-for="mode in PROVISIONING_MODES" :key="mode" :value="mode">
                {{ t.provisioning_modes?.[mode] ?? mode }}
              </option>
            </NativeSelect>
          </LabelledField>
        </template>
        <template v-if="bindingForm.type === 'password'">
          <LabelledField
            v-slot="{ field }"
            :label="t.shared_password"
            :help="t.password_rules"
            :error="bindingForm.errors.password"
            error-id="binding-password-error"
          >
            <Input
              v-bind="field"
              v-model="bindingForm.password"
              name="password"
              type="password"
              autocomplete="new-password"
              required
              data-1p-ignore
              data-lpignore="true"
              data-bwignore
            />
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.confirm_password"
            error-id="binding-password-confirmation-error"
          >
            <Input
              v-bind="field"
              v-model="bindingForm.password_confirmation"
              name="password_confirmation"
              type="password"
              autocomplete="new-password"
              required
              data-1p-ignore
              data-lpignore="true"
              data-bwignore
            />
          </LabelledField>
        </template>
        <LabelledField
          v-slot="{ field }"
          :label="t.other_config"
          :error="bindingForm.errors.config"
          error-id="binding-config-error"
          class="sm:col-span-2"
        >
          <Textarea
            v-bind="field"
            v-model="bindingForm.config"
            name="config"
            rows="2"
            class="font-mono"
          />
        </LabelledField>
        <CheckField id="binding-shareable" v-model="bindingForm.shareable" class="sm:col-span-2">
          {{ t.shareable }}
        </CheckField>
        <div class="sm:col-span-2">
          <Button type="submit" :disabled="bindingForm.processing">{{ t.create_binding }}</Button>
        </div>
      </form>
    </PagePanel>

    <!-- RM-411: methods set up for the organisation or the installation, read-only here -->
    <PagePanel
      v-if="inheritedBindings.length"
      :title="t.inherited_heading"
      flush
      data-testid="inherited-bindings"
    >
      <p class="text-muted-foreground px-5 pt-5 text-sm">{{ t.inherited_intro }}</p>
      <Table :label="t.inherited_heading">
        <thead>
          <tr>
            <th scope="col">{{ t.col_name }}</th>
            <th scope="col">{{ t.type }}</th>
            <th scope="col">{{ t.col_state }}</th>
            <th scope="col">{{ t.inherited_from }}</th>
            <th scope="col">
              <span class="sr-only">{{ t.col_actions }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="binding in inheritedBindings" :key="binding.id">
            <th scope="row" class="break-words">{{ binding.name }}</th>
            <td>
              <code class="font-mono">{{ binding.type }}</code>
            </td>
            <td>
              <StatusBadge :tone="STATE_TONES[binding.state] ?? 'neutral'">{{
                binding.state
              }}</StatusBadge>
            </td>
            <td>{{ t.inherited_scopes?.[binding.scope] ?? binding.scope }}</td>
            <td class="text-right">
              <a v-if="binding.href" :href="binding.href" class="underline underline-offset-2">{{
                t.change_there
              }}</a>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <!-- Policy -->
    <PagePanel :title="t.reader_policy" flush>
      <div v-if="errors.policy" class="border-b p-5">
        <PageNotice
          :lang="refusalLang(errors.policy)"
          tone="danger"
          role="alert"
          data-testid="policy-error"
        >
          {{ errors.policy }}
        </PageNotice>
      </div>

      <div v-if="!policy" class="flex flex-col items-start gap-4 p-5 text-sm">
        <p class="text-muted-foreground">
          {{ fill(t.no_policy, { visibility: project.visibility }) }}
        </p>
        <Button type="button" data-testid="create-policy" @click="createPolicy">
          {{ t.create_policy }}
        </Button>
      </div>

      <template v-else>
        <!-- 🛑 SPEC 8.12.19: a zero-rule policy denies, and says so in red. -->
        <div v-if="policy.rules.length === 0" class="p-5">
          <PageNotice
            tone="danger"
            role="alert"
            class="border-destructive border-2 font-semibold"
            data-testid="zero-rule-banner"
          >
            {{ t.zero_rules }}
          </PageNotice>
        </div>

        <!--
          SPEC 8.12.7: a policy allowed to admit by network alone is marked
          weak where it is configured. The guide said so and nothing did
          (RM-774, B73-9).
        -->
        <div v-if="policy.allow_network_only_access" class="border-b p-5">
          <PageNotice tone="warning" role="note" data-testid="network-only-warning">
            {{ t.network_only_warning }}
          </PageNotice>
        </div>

        <div v-if="errors.rule" class="border-b p-5">
          <PageNotice
            :lang="refusalLang(errors.rule)"
            tone="danger"
            role="alert"
            data-testid="rule-error"
          >
            {{ errors.rule }}
          </PageNotice>
        </div>

        <ol v-if="policy.rules.length" class="divide-y text-sm">
          <li
            v-for="(rule, index) in policy.rules"
            :key="rule.id"
            class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3"
            :data-rule="rule.label"
          >
            <span class="text-muted-foreground w-5 text-right tabular-nums" aria-hidden="true">{{
              index + 1
            }}</span>
            <StatusBadge :tone="rule.effect === 'deny' ? 'danger' : 'success'">
              <strong class="font-mono font-semibold">{{ rule.effect }}</strong>
            </StatusBadge>
            <span class="min-w-0 flex-1 basis-48">
              <span class="font-semibold break-words">{{ rule.label }}</span>
              <code class="text-muted-foreground block font-mono text-xs break-all">{{
                JSON.stringify(rule.requirement)
              }}</code>
            </span>
            <ConfirmButton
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
          class="grid gap-4 border-t p-5 sm:grid-cols-2"
          data-testid="rule-form"
          @submit.prevent="addRule"
        >
          <LabelledField
            v-slot="{ field }"
            :label="t.label"
            :error="ruleForm.errors.label"
            error-id="rule-label-error"
          >
            <Input v-bind="field" v-model="ruleForm.label" name="label" required />
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.effect"
            :error="ruleForm.errors.effect"
            error-id="rule-effect-error"
          >
            <NativeSelect v-bind="field" v-model="ruleForm.effect" name="effect">
              <option value="allow">{{ t.allow }}</option>
              <option value="deny">{{ t.deny }}</option>
            </NativeSelect>
          </LabelledField>
          <LabelledField v-slot="{ field }" :label="t.who" class="sm:col-span-2">
            <NativeSelect
              v-bind="field"
              :model-value="choice"
              data-testid="requirement-choice"
              @update:model-value="chooseRequirement(Number($event))"
            >
              <option v-for="(c, index) in requirementChoices" :key="index" :value="index">
                {{ c.label }}
              </option>
            </NativeSelect>
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.requirement"
            :error="ruleForm.errors.requirement"
            error-id="rule-requirement-error"
            class="sm:col-span-2"
          >
            <Textarea
              v-bind="field"
              v-model="ruleForm.requirement"
              name="requirement"
              rows="2"
              class="font-mono"
            />
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.versions"
            :error="ruleForm.errors.versions"
            error-id="rule-versions-error"
          >
            <Input v-bind="field" v-model="ruleForm.versions" name="versions" />
          </LabelledField>
          <LabelledField
            v-slot="{ field }"
            :label="t.paths"
            :error="ruleForm.errors.paths"
            error-id="rule-paths-error"
          >
            <Input v-bind="field" v-model="ruleForm.paths" name="paths" />
          </LabelledField>
          <div class="sm:col-span-2">
            <Button type="submit" :disabled="ruleForm.processing">{{ t.add_rule }}</Button>
          </div>
        </form>
      </template>
    </PagePanel>

    <!-- Share links and reader tokens -->
    <PagePanel :title="t.share_heading" flush>
      <div v-if="issuedSecret" class="border-b p-5">
        <PageNotice tone="warning" :title="t.copy_now" data-testid="issued-secret">
          <span class="text-foreground font-mono break-all">{{
            issuedSecret.url ?? issuedSecret.secret
          }}</span>
        </PageNotice>
      </div>

      <div v-if="errors.share" class="border-b p-5">
        <PageNotice
          :lang="refusalLang(errors.share)"
          tone="danger"
          role="alert"
          data-testid="share-error"
        >
          {{ errors.share }}
        </PageNotice>
      </div>

      <Table v-if="shareLinks.length" :label="t.share_heading" class="min-w-[44rem]">
        <thead>
          <tr>
            <th scope="col">{{ t.label }}</th>
            <th scope="col">{{ t.kind }}</th>
            <th scope="col">{{ t.expires }}</th>
            <th scope="col">{{ t.uses }}</th>
            <th scope="col">{{ t.col_status }}</th>
            <th scope="col">
              <span class="sr-only">{{ t.col_actions }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="link in shareLinks" :key="link.id" :data-share="link.label">
            <th scope="row" class="break-words">{{ link.label }}</th>
            <td>
              <code class="font-mono">{{ link.kind }}</code>
              <span v-if="link.for_agents" class="text-muted-foreground text-sm">
                · {{ t.for_agents_short }}</span
              >
            </td>
            <td>
              <time v-if="link.expires_at" :datetime="link.expires_at">{{
                localTime(link.expires_at)
              }}</time>
              <template v-else>—</template>
            </td>
            <td class="tabular-nums">
              {{ link.uses }}<template v-if="link.max_uses"> / {{ link.max_uses }}</template>
            </td>
            <td>
              <StatusBadge :tone="link.revoked_at ? 'neutral' : 'success'">
                {{ link.revoked_at ? t.revoked : t.live }}
              </StatusBadge>
            </td>
            <td class="text-right">
              <ConfirmButton
                v-if="!link.revoked_at"
                :label="t.revoke"
                :question="fill(t.revoke_question, { name: link.label })"
                :cancel="t.cancel"
                :data-testid="`revoke-${link.label}`"
                @confirm="revoke(link)"
              />
            </td>
          </tr>
        </tbody>
      </Table>

      <form
        v-if="shareBindings.length"
        :class="['grid gap-4 p-5 sm:grid-cols-2', shareLinks.length ? 'border-t' : '']"
        data-testid="share-form"
        @submit.prevent="issue"
      >
        <LabelledField
          v-slot="{ field }"
          :label="t.binding"
          :error="shareForm.errors.binding_id"
          error-id="share-binding-id-error"
        >
          <NativeSelect v-bind="field" v-model="shareForm.binding_id" name="binding_id" required>
            <option v-for="b in shareBindings" :key="b.id" :value="b.id">{{ b.name }}</option>
          </NativeSelect>
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.kind"
          :error="shareForm.errors.kind"
          error-id="share-kind-error"
        >
          <NativeSelect v-bind="field" v-model="shareForm.kind" name="kind">
            <option value="shared_link">{{ t.share_link }}</option>
            <option value="reader_token">{{ t.reader_token }}</option>
          </NativeSelect>
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.label"
          :error="shareForm.errors.label"
          error-id="share-label-error"
        >
          <Input v-bind="field" v-model="shareForm.label" name="label" required />
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.expires"
          :error="shareForm.errors.expires_at"
          error-id="share-expires-at-error"
        >
          <Input
            v-bind="field"
            v-model="shareForm.expires_at"
            name="expires_at"
            type="datetime-local"
          />
        </LabelledField>
        <!-- RM-504: a link counts its openings, and a token for agents its MCP requests; no other token is counted. -->
        <LabelledField
          v-if="shareForm.kind === 'shared_link' || shareForm.for_agents"
          v-slot="{ field }"
          :label="t.max_uses"
          :error="shareForm.errors.max_uses"
          error-id="share-max-uses-error"
        >
          <Input
            v-bind="field"
            v-model="shareForm.max_uses"
            name="max_uses"
            type="number"
            min="1"
          />
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.password_optional"
          :error="shareForm.errors.password"
          error-id="share-password-error"
        >
          <Input
            v-bind="field"
            v-model="shareForm.password"
            name="password"
            type="password"
            autocomplete="new-password"
            data-1p-ignore
            data-lpignore="true"
            data-bwignore
          />
        </LabelledField>
        <label
          v-if="shareForm.kind === 'reader_token'"
          for="share-for-agents"
          class="hover:bg-muted flex min-h-11 cursor-pointer items-start gap-3 rounded-md px-2 py-2 sm:col-span-2"
        >
          <Checkbox
            id="share-for-agents"
            v-model="shareForm.for_agents"
            class="mt-0.5"
            data-testid="share-for-agents"
          />
          <span class="flex flex-col">
            <span class="text-sm">{{ t.for_agents }}</span>
            <span class="text-muted-foreground text-sm">{{ t.for_agents_hint }}</span>
          </span>
        </label>
        <div class="sm:col-span-2">
          <Button type="submit" :disabled="shareForm.processing">{{ t.issue }}</Button>
        </div>
      </form>
      <p v-else class="text-muted-foreground p-5 text-sm">
        {{ t.no_share_bindings }}
      </p>
    </PagePanel>

    <!-- §8.12.15 (RM-373): end every reader session now, as after a leak. -->
    <PagePanel :title="t.sessions_heading" :intro="t.sessions_intro" data-testid="reader-sessions">
      <ConfirmButton
        :label="t.sign_readers_out"
        :question="t.sign_readers_out_question"
        :cancel="t.cancel"
        data-testid="sign-readers-out"
        @confirm="signReadersOut"
      />
    </PagePanel>
  </PageBody>
</template>
