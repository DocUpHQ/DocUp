<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The organisation's people, their roles and its invitations (§8.2.3, §8.2.4,
  §12.1; §17 P48 D3, RM-320).

  - Everybody with a role here, each role in words. A role on a project
    names the project.
  - 🛑 Taking a role away and withdrawing an invitation ask first, by name
    (WCAG 3.3.4): the person loses access the moment it is confirmed.
  - 🛑 An invitation's link is shown once, straight after it is created, and
    can be copied with one press. DocUp keeps only its hash.
  - Somebody new arrives by invitation; the role form offers only people
    already here.
-->
<script setup>
import { Head, router, useForm } from '@inertiajs/vue3'
import { Copy } from '@lucide/vue'
import { computed, ref } from 'vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import HelpDialog from '@/Components/HelpDialog.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import RoleDefinitions from '@/Components/RoleDefinitions.vue'
import { Badge } from '@/Components/ui/badge'
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  people: { type: Array, required: true },
  invitations: { type: Array, required: true },
  roles: { type: Array, required: true },
  projects: { type: Array, required: true },
  me: { type: String, required: true },
  may: { type: Object, required: true },
  issued: { type: Object, default: null },
  status: { type: String, default: null },
  // Inertia's shared validation errors; `member` and `invitation` are refusals from the server.
  errors: { type: Object, default: () => ({}) },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const base = computed(() => `/o/${props.organisation.slug}/members`)

/** A role in words, with its project when it has one. */
function roleLabel(role) {
  const name = props.t.roles?.[role.role] ?? role.role

  return role.project ? fill(props.t.on_project, { role: name, project: role.project }) : name
}

const needsProject = (value) => props.roles.find((role) => role.value === value)?.project === true

// ── Roles ──────────────────────────────────────────────────────────────────
const granting = useForm({ user: '', role: '', project: '' })

function grant() {
  granting
    .transform((data) => ({ ...data, project: needsProject(data.role) ? data.project : null }))
    .post(`${base.value}/roles`, { preserveScroll: true, onSuccess: () => granting.reset() })
}

function revoke(role) {
  router.delete(`${base.value}/roles/${role.id}`, { preserveScroll: true })
}

// ── Invitations ────────────────────────────────────────────────────────────
const inviting = useForm({ email: '', role: '', project: '' })

function invite() {
  inviting
    .transform((data) => ({ ...data, project: needsProject(data.role) ? data.project : null }))
    .post(`${base.value}/invitations`, { preserveScroll: true, onSuccess: () => inviting.reset() })
}

function withdraw(invitation) {
  router.delete(`${base.value}/invitations/${invitation.id}`, { preserveScroll: true })
}

const copied = ref(false)

async function copy() {
  await navigator.clipboard?.writeText(props.issued.url)
  copied.value = true
}
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" />

    <PageNotice v-if="status" tone="success" data-testid="members-status">
      {{ t.status?.[status] ?? status }}
    </PageNotice>
    <PageNotice
      v-if="
        (errors.member && !granting.errors.member) ||
        (errors.invitation && !inviting.errors.invitation)
      "
      tone="danger"
      role="alert"
      data-testid="members-refusal"
    >
      {{ errors.member ?? errors.invitation }}
    </PageNotice>
    <PageNotice
      v-if="issued"
      tone="warning"
      :title="fill(t.issued_title, { email: issued.email })"
      data-testid="issued-invitation"
    >
      <span class="flex flex-col gap-3">
        <span>{{ t.issued_body }}</span>
        <span class="flex flex-wrap items-center gap-3">
          <code class="text-foreground font-mono break-all">{{ issued.url }}</code>
          <Button type="button" variant="outline" size="sm" data-invitation-copy @click="copy">
            <Copy aria-hidden="true" />
            {{ t.copy }}
          </Button>
          <span role="status">{{ copied ? t.copied : '' }}</span>
        </span>
      </span>
    </PageNotice>
    <PageNotice v-if="!may.assign && !may.invite" role="note">{{ t.no_manage }}</PageNotice>

    <PagePanel :title="t.people" flush>
      <p v-if="people.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>
      <Table v-else :label="t.people" class="min-w-[40rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[40%]">{{ t.col_person }}</th>
            <th scope="col" class="w-[60%]">{{ t.col_roles }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="person in people" :key="person.id" :data-person="person.id">
            <th scope="row">
              <span class="block font-semibold">
                {{ person.name }}
                <Badge v-if="person.id === me" variant="secondary" class="ml-1">{{ t.you }}</Badge>
              </span>
              <span class="text-muted-foreground block text-sm font-normal break-all">
                {{ person.email }}
              </span>
            </th>
            <td>
              <ul class="flex flex-col gap-2">
                <li
                  v-for="role in person.roles"
                  :key="role.id"
                  class="flex flex-wrap items-center justify-between gap-2"
                  :data-role="role.id"
                >
                  <span>{{ roleLabel(role) }}</span>
                  <!--
                    RM-341: the last administrator's role is never offered for
                    removal; the server refuses it too, under a lock.
                  -->
                  <span
                    v-if="may.assign && role.last_admin"
                    class="text-muted-foreground text-sm"
                    data-role-last-admin
                  >
                    {{ t.last_admin }}
                  </span>
                  <ConfirmButton
                    v-else-if="may.assign"
                    :label="t.remove_role"
                    :question="
                      fill(t.remove_question, { role: roleLabel(role), name: person.name })
                    "
                    :cancel="t.cancel"
                    :aria-label="
                      fill(t.remove_role_named, { role: roleLabel(role), name: person.name })
                    "
                    :data-role-remove="role.id"
                    @confirm="revoke(role)"
                  />
                </li>
              </ul>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <PagePanel v-if="may.invite" :title="t.invitations" flush>
      <p v-if="invitations.length === 0" class="text-muted-foreground p-5">
        {{ t.invitations_empty }}
      </p>
      <Table v-else :label="t.invitations" class="min-w-[40rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[35%]">{{ t.col_invited }}</th>
            <th scope="col" class="w-[30%]">{{ t.col_role }}</th>
            <th scope="col" class="w-[20%]">{{ t.col_expires }}</th>
            <th scope="col" class="w-[15%] text-right">{{ t.col_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="invitation in invitations"
            :key="invitation.id"
            :data-invitation="invitation.id"
          >
            <th scope="row" class="break-all">{{ invitation.email }}</th>
            <td>{{ roleLabel(invitation) }}</td>
            <td>{{ invitation.expires_on }}</td>
            <td class="text-right">
              <ConfirmButton
                :label="t.withdraw"
                :question="fill(t.withdraw_question, { email: invitation.email })"
                :cancel="t.cancel"
                :aria-label="fill(t.withdraw_named, { email: invitation.email })"
                :data-invitation-withdraw="invitation.id"
                @confirm="withdraw(invitation)"
              />
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <div v-if="may.assign || may.invite" class="grid gap-6 lg:grid-cols-2">
      <PagePanel v-if="may.assign" :title="t.grant" :intro="t.grant_intro">
        <template #action>
          <HelpDialog
            :label="t.role_help.open"
            :title="t.role_help.title"
            :intro="t.role_help.intro"
            :close-label="t.role_help.close"
          >
            <RoleDefinitions :roles="roles" :t="t" />
          </HelpDialog>
        </template>
        <form class="flex flex-col gap-4" data-testid="grant-form" @submit.prevent="grant">
          <LabelledField
            id="grant-person"
            v-slot="{ field }"
            :label="t.person"
            :error="granting.errors.user"
          >
            <NativeSelect v-bind="field" v-model="granting.user" name="user" required>
              <option value="" disabled>{{ t.choose }}</option>
              <option v-for="person in people" :key="person.id" :value="person.id">
                {{ person.name }} ({{ person.email }})
              </option>
            </NativeSelect>
          </LabelledField>
          <LabelledField
            id="grant-role"
            v-slot="{ field }"
            :label="t.role"
            :error="granting.errors.role"
          >
            <NativeSelect v-bind="field" v-model="granting.role" name="role" required>
              <option value="" disabled>{{ t.choose }}</option>
              <option v-for="role in roles" :key="role.value" :value="role.value">
                {{ t.roles?.[role.value] ?? role.value }}
              </option>
            </NativeSelect>
          </LabelledField>
          <LabelledField
            v-if="needsProject(granting.role)"
            id="grant-project"
            v-slot="{ field }"
            :label="t.project"
            :help="t.project_help"
            :error="granting.errors.project"
          >
            <NativeSelect v-bind="field" v-model="granting.project" name="project" required>
              <option value="" disabled>{{ t.choose }}</option>
              <option v-for="project in projects" :key="project.id" :value="project.id">
                {{ project.name }}
              </option>
            </NativeSelect>
          </LabelledField>
          <!-- RM-785 (B39-11): a refusal of this form is shown in it, not above the page. -->
          <p
            v-if="granting.errors.member"
            role="alert"
            class="text-destructive text-sm"
            data-testid="grant-refusal"
          >
            {{ granting.errors.member }}
          </p>
          <div>
            <Button type="submit" :disabled="granting.processing" data-role-grant>
              {{ t.grant_submit }}
            </Button>
          </div>
        </form>
      </PagePanel>

      <PagePanel v-if="may.invite" :title="t.invite" :intro="t.invite_intro">
        <template #action>
          <HelpDialog
            :label="t.role_help.open"
            :title="t.role_help.title"
            :intro="t.role_help.intro"
            :close-label="t.role_help.close"
          >
            <RoleDefinitions :roles="roles" :t="t" />
          </HelpDialog>
        </template>
        <form class="flex flex-col gap-4" data-testid="invite-form" @submit.prevent="invite">
          <FormField
            v-model="inviting.email"
            name="email"
            type="email"
            :label="t.email"
            :error="inviting.errors.email"
            required
            maxlength="255"
            autocomplete="off"
          />
          <LabelledField
            id="invite-role"
            v-slot="{ field }"
            :label="t.role"
            :error="inviting.errors.role"
          >
            <NativeSelect v-bind="field" v-model="inviting.role" name="role" required>
              <option value="" disabled>{{ t.choose }}</option>
              <option v-for="role in roles" :key="role.value" :value="role.value">
                {{ t.roles?.[role.value] ?? role.value }}
              </option>
            </NativeSelect>
          </LabelledField>
          <LabelledField
            v-if="needsProject(inviting.role)"
            id="invite-project"
            v-slot="{ field }"
            :label="t.project"
            :help="t.project_help"
            :error="inviting.errors.project"
          >
            <NativeSelect v-bind="field" v-model="inviting.project" name="project" required>
              <option value="" disabled>{{ t.choose }}</option>
              <option v-for="project in projects" :key="project.id" :value="project.id">
                {{ project.name }}
              </option>
            </NativeSelect>
          </LabelledField>
          <p
            v-if="inviting.errors.invitation"
            role="alert"
            class="text-destructive text-sm"
            data-testid="invite-refusal"
          >
            {{ inviting.errors.invitation }}
          </p>
          <div>
            <Button type="submit" :disabled="inviting.processing" data-invitation-create>
              {{ t.invite_submit }}
            </Button>
          </div>
        </form>
      </PagePanel>
    </div>
  </PageBody>
</template>
