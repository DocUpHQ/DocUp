<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  One team (§8.2.3, §17 P48 D3; RM-320): who is in it and, for somebody who
  may change it, adding and removing people, its name, and deleting it.

  🛑 Removing a person and deleting the team ask first, by name (WCAG 3.3.4):
  people lose what the team was given the moment either is confirmed.
-->
<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { ArrowLeft } from '@lucide/vue'
import { computed } from 'vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  team: { type: Object, required: true },
  members: { type: Array, required: true },
  candidates: { type: Array, required: true },
  may: { type: Object, required: true },
  status: { type: String, default: null },
  // Inertia's shared validation errors; `team` is a refusal from the server.
  errors: { type: Object, default: () => ({}) },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const list = computed(() => `/o/${props.organisation.slug}/teams`)
const base = computed(() => `${list.value}/${props.team.slug}`)

const name = (member) => member.name ?? props.t.someone

const adding = useForm({ user: '' })
const renaming = useForm({ name: props.team.name, slug: props.team.slug })

function add() {
  adding.post(`${base.value}/members`, { preserveScroll: true, onSuccess: () => adding.reset() })
}

function rename() {
  renaming.patch(base.value, { preserveScroll: true })
}

function remove(member) {
  router.delete(`${base.value}/members/${member.id}`, { preserveScroll: true })
}

function destroy() {
  router.delete(base.value)
}
</script>

<template>
  <Head :title="`${team.name} — ${t.title}`" />

  <PageBody>
    <div>
      <Button variant="ghost" size="sm" as-child>
        <Link :href="list" data-team-back><ArrowLeft aria-hidden="true" />{{ t.back }}</Link>
      </Button>
    </div>

    <PageHeader :title="team.name" />

    <PageNotice v-if="status" tone="success" data-testid="team-status">
      {{ t.status?.[status] ?? status }}
    </PageNotice>
    <PageNotice v-if="errors.team" tone="danger" role="alert" data-testid="team-refusal">
      {{ errors.team }}
    </PageNotice>
    <PageNotice v-if="!may.manage" role="note">{{ t.no_manage }}</PageNotice>

    <PagePanel :title="t.members" flush>
      <p v-if="members.length === 0" class="text-muted-foreground p-5">{{ t.members_empty }}</p>

      <Table v-else :label="t.members" class="min-w-[32rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[40%]">{{ t.col_person }}</th>
            <th scope="col" class="w-[40%]">{{ t.col_email }}</th>
            <th v-if="may.manage" scope="col" class="w-[20%] text-right">{{ t.col_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="member in members" :key="member.id" :data-member="member.id">
            <th scope="row">{{ name(member) }}</th>
            <td class="break-all">{{ member.email ?? '' }}</td>
            <td v-if="may.manage" class="text-right">
              <ConfirmButton
                :label="t.remove"
                :question="fill(t.remove_question, { name: name(member), team: team.name })"
                :cancel="t.cancel"
                :aria-label="fill(t.remove_named, { name: name(member) })"
                :data-member-remove="member.id"
                @confirm="remove(member)"
              />
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <template v-if="may.manage">
      <PagePanel :title="t.add">
        <p v-if="candidates.length === 0" class="text-muted-foreground">{{ t.nobody_left }}</p>
        <form v-else class="flex flex-col gap-4" data-testid="member-form" @submit.prevent="add">
          <LabelledField
            id="team-person"
            v-slot="{ field }"
            class="max-w-xl"
            :label="t.person"
            :help="t.person_help"
            :error="adding.errors.user"
          >
            <NativeSelect v-bind="field" v-model="adding.user" name="user" required>
              <option value="" disabled>{{ t.person }}</option>
              <option v-for="person in candidates" :key="person.id" :value="person.id">
                {{ person.name }} ({{ person.email }})
              </option>
            </NativeSelect>
          </LabelledField>
          <div>
            <Button type="submit" :disabled="adding.processing || !adding.user" data-member-add>
              {{ t.add_submit }}
            </Button>
          </div>
        </form>
      </PagePanel>

      <PagePanel :title="t.rename">
        <form class="flex flex-col gap-5" data-testid="rename-form" @submit.prevent="rename">
          <FormField
            v-model="renaming.name"
            name="name"
            :label="t.name"
            :error="renaming.errors.name"
            class="max-w-xl"
            required
            maxlength="160"
          />
          <FormField
            v-model="renaming.slug"
            name="slug"
            :label="t.slug"
            :help="t.slug_help"
            :error="renaming.errors.slug"
            class="max-w-xl"
            required
            maxlength="80"
            pattern="[a-z0-9-]+"
            autocapitalize="none"
            spellcheck="false"
          />
          <div>
            <Button type="submit" :disabled="renaming.processing">{{ t.rename_submit }}</Button>
          </div>
        </form>
      </PagePanel>

      <div>
        <ConfirmButton
          :label="t.delete"
          :question="fill(t.delete_question, { team: team.name })"
          :cancel="t.cancel"
          variant="destructive"
          size="default"
          data-team-delete
          @confirm="destroy"
        />
      </div>
    </template>
  </PageBody>
</template>
