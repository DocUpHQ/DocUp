<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  SPEC 8.12.3 (RM-411): the installation's or an organisation's own sign-in
  methods, and their group mappings (RM-817). The same lifecycle as a
  project's Access page — create, probe, test a login, activate — at the
  scope that serves every project below it. Every decision is the server's:
  which types may be made here, whether a state may follow another, and
  whether a reader group may be mapped, arrive as data or as a refusal.
-->
<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import CheckField from '@/Components/CheckField.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { Textarea } from '@/Components/ui/textarea'
import { fill, refusalLang } from '@/messages.js'

const props = defineProps({
  scope: { type: String, required: true },
  organisation: { type: Object, default: null },
  base: { type: String, required: true },
  bindings: { type: Array, required: true },
  types: { type: Array, required: true },
  organisations: { type: Array, default: () => [] },
  status: { type: String, default: null },

  // SPEC 9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const errors = computed(() => usePage().props.errors ?? {})
const installation = computed(() => props.scope === 'installation')

const notice = computed(() => {
  const messages = typeof props.t.statuses === 'object' ? props.t.statuses : {}
  if (!props.status || typeof messages[props.status] !== 'string') return null
  const failed = props.status.endsWith('-failed')
  return {
    text: messages[props.status],
    tone: failed ? 'danger' : 'success',
    role: failed ? 'alert' : 'status',
  }
})

const bindingForm = useForm({
  type: props.types[0] ?? '',
  name: '',
  issuer: '',
  client_id: '',
  client_secret: '',
  provisioning: 'create_reader',
  password: '',
  password_confirmation: '',
  config: '',
  shareable: false,
})
const PROVISIONING_MODES = ['disabled', 'create_reader', 'create_reader_and_map_groups']

function createBinding() {
  bindingForm.post(props.base, {
    preserveScroll: true,
    onSuccess: () => bindingForm.reset(),
    onFinish: () => bindingForm.reset('password', 'password_confirmation'),
  })
}

const passwordForm = useForm({ password: '', password_confirmation: '' })
const changingPassword = ref(null)

function changePassword(binding) {
  passwordForm.put(`${props.base}/${binding.id}/password`, {
    preserveScroll: true,
    onSuccess: () => (changingPassword.value = null),
    onFinish: () => passwordForm.reset(),
  })
}

function transition(binding, state) {
  router.patch(`${props.base}/${binding.id}`, { state }, { preserveScroll: true })
}

function probe(binding) {
  router.post(`${props.base}/${binding.id}/probe`, {}, { preserveScroll: true })
}

function presentsACredential(binding) {
  return ['shared_link', 'reader_token', 'password'].includes(binding.type)
}

function testLogin(binding) {
  router.post(`${props.base}/${binding.id}/test-login`)
}

const credentialTest = useForm({ credential: '', password: '' })
const testing = ref(null)

function testWithCredential(binding) {
  credentialTest.post(`${props.base}/${binding.id}/test-login`, {
    preserveScroll: true,
    onFinish: () => credentialTest.reset(),
    onSuccess: () => (testing.value = null),
  })
}

function removeBinding(binding) {
  router.delete(`${props.base}/${binding.id}`, { preserveScroll: true })
}

// RM-817: a provider group mapped to a reader group, for one organisation.
const mappingForm = useForm({
  binding: '',
  provider_group: '',
  reader_group: '',
  organisation_id: props.organisations[0]?.id ?? '',
})

function addMapping(binding) {
  mappingForm
    .transform((data) => ({
      provider_group: data.provider_group,
      reader_group: data.reader_group,
      ...(installation.value ? { organisation_id: data.organisation_id } : {}),
    }))
    .post(`${props.base}/${binding.id}/group-mappings`, {
      preserveScroll: true,
      onSuccess: () => mappingForm.reset('provider_group', 'reader_group'),
    })
}

function removeMapping(binding, mapping) {
  router.delete(`${props.base}/${binding.id}/group-mappings/${mapping.id}`, {
    preserveScroll: true,
  })
}

function organisationName(id) {
  return props.organisations.find((o) => o.id === id)?.name ?? id
}

const STATE_TONES = { active: 'success', verifying: 'info', degraded: 'warning' }

const nextStates = {
  draft: ['verifying'],
  verifying: ['active', 'draft', 'disabled'],
  active: ['disabled'],
  degraded: ['verifying', 'disabled'],
  disabled: ['draft'],
}

const heading = computed(() =>
  installation.value ? t_('installation_heading') : t_('organisation_heading'),
)
const intro = computed(() =>
  installation.value ? t_('installation_intro') : t_('organisation_intro'),
)

function t_(key) {
  return fill(props.t[key] ?? key, { organisation: props.organisation?.name ?? '' })
}
</script>

<template>
  <Head :title="heading" />

  <PageBody>
    <PageHeader :title="heading" :intro="intro" />

    <PageNotice
      v-if="notice"
      :tone="notice.tone"
      :role="notice.role"
      data-testid="sign-in-status"
      >{{ notice.text }}</PageNotice
    >

    <PagePanel :title="t.bindings_heading" flush>
      <div v-if="errors.binding || errors.mapping" class="border-b p-5">
        <PageNotice
          :lang="refusalLang(errors.binding ?? errors.mapping)"
          tone="danger"
          role="alert"
          data-testid="binding-error"
        >
          {{ errors.binding ?? errors.mapping }}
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
              <StatusBadge v-if="binding.probe?.passed === true" tone="success">{{
                t.probe_passed
              }}</StatusBadge>
              <StatusBadge v-else-if="binding.probe?.passed === false" tone="danger">{{
                t.probe_failed
              }}</StatusBadge>
              <template v-else>—</template>
            </td>
            <td>{{ binding.verified_at ? t.yes : t.no }}</td>
            <td>
              <span class="flex flex-wrap justify-end gap-2">
                <Button type="button" variant="outline" size="sm" @click="probe(binding)">{{
                  t.probe
                }}</Button>
                <Button
                  v-if="binding.state === 'verifying'"
                  type="button"
                  variant="outline"
                  size="sm"
                  :data-testid="`test-login-${binding.name}`"
                  @click="
                    presentsACredential(binding) ? (testing = binding.id) : testLogin(binding)
                  "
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
        <p class="w-full">{{ fill(t.test_intro, { binding: binding.name }) }}</p>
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
            <option v-for="type in types" :key="type" :value="type">
              {{ t.type_names?.[type] ?? type }}
            </option>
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

    <!-- RM-817: group mappings, one panel per method -->
    <PagePanel
      v-for="binding in bindings"
      :key="`mappings-${binding.id}`"
      :title="fill(t.mappings_heading, { binding: binding.name })"
      flush
      :data-testid="`mappings-${binding.name}`"
    >
      <p class="text-muted-foreground px-5 pt-5 text-sm">
        {{ installation ? t.mappings_intro_installation : t.mappings_intro_organisation }}
      </p>
      <Table
        v-if="binding.mappings.length"
        :label="fill(t.mappings_heading, { binding: binding.name })"
      >
        <thead>
          <tr>
            <th scope="col">{{ t.provider_group }}</th>
            <th scope="col">{{ t.reader_group }}</th>
            <th v-if="installation" scope="col">{{ t.for_organisation }}</th>
            <th scope="col">
              <span class="sr-only">{{ t.col_actions }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="mapping in binding.mappings" :key="mapping.id">
            <th scope="row" class="font-mono break-all">{{ mapping.provider_group }}</th>
            <td>{{ mapping.reader_group ?? mapping.role }}</td>
            <td v-if="installation">
              {{ mapping.organisation_id ? organisationName(mapping.organisation_id) : '—' }}
            </td>
            <td class="text-right">
              <ConfirmButton
                :label="t.remove_mapping"
                :question="fill(t.remove_mapping_question, { group: mapping.provider_group })"
                :cancel="t.cancel"
                :data-testid="`remove-mapping-${mapping.provider_group}`"
                @confirm="removeMapping(binding, mapping)"
              />
            </td>
          </tr>
        </tbody>
      </Table>
      <p v-else class="text-muted-foreground px-5 pt-3 text-sm">{{ t.no_mappings }}</p>

      <form
        class="grid gap-4 p-5 sm:grid-cols-3"
        :data-testid="`mapping-form-${binding.name}`"
        @submit.prevent="addMapping(binding)"
      >
        <LabelledField
          v-slot="{ field }"
          :label="t.provider_group"
          :help="t.provider_group_help"
          :error="mappingForm.errors.provider_group"
          :error-id="`mapping-provider-error-${binding.id}`"
        >
          <Input
            v-bind="field"
            v-model="mappingForm.provider_group"
            name="provider_group"
            required
            class="font-mono"
          />
        </LabelledField>
        <LabelledField
          v-slot="{ field }"
          :label="t.reader_group"
          :error="mappingForm.errors.reader_group"
          :error-id="`mapping-reader-error-${binding.id}`"
        >
          <Input v-bind="field" v-model="mappingForm.reader_group" name="reader_group" required />
        </LabelledField>
        <LabelledField
          v-if="installation"
          v-slot="{ field }"
          :label="t.for_organisation"
          :error="mappingForm.errors.organisation_id"
          :error-id="`mapping-organisation-error-${binding.id}`"
        >
          <NativeSelect
            v-bind="field"
            v-model="mappingForm.organisation_id"
            name="organisation_id"
            required
          >
            <option v-for="o in organisations" :key="o.id" :value="o.id">{{ o.name }}</option>
          </NativeSelect>
        </LabelledField>
        <div class="sm:col-span-3">
          <Button type="submit" :disabled="mappingForm.processing">{{ t.add_mapping }}</Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
