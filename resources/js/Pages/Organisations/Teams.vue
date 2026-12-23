<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The organisation's teams (§8.2.3, §17 P48 D3; RM-320): each team, how many
  people are in it, and a form to create one for somebody who may.
-->
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'

const props = defineProps({
  organisation: { type: Object, required: true },
  teams: { type: Array, required: true },
  may: { type: Object, required: true },
  // Inertia's shared validation errors; `team` is a refusal from the server.
  errors: { type: Object, default: () => ({}) },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const base = computed(() => `/o/${props.organisation.slug}/teams`)

const form = useForm({ name: '', slug: '' })

/*
 * The server's rule, CollectionAlias: a letter or digit at each end, and
 * hyphens and underscores between. Browsers compile `pattern` with the `v`
 * flag, where the old class's bare trailing hyphen is an error, so they
 * dropped the check (RM-785, B39-9). The hyphen is escaped here.
 */
const SLUG_PATTERN = '[a-z0-9]([a-z0-9_\\-]*[a-z0-9])?'

function create() {
  form.post(base.value, { preserveScroll: true })
}
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PageNotice
      v-if="errors.team && !form.errors.team"
      tone="danger"
      role="alert"
      data-testid="teams-refusal"
    >
      {{ errors.team }}
    </PageNotice>
    <PageNotice v-if="!may.manage" role="note">{{ t.no_manage }}</PageNotice>

    <PagePanel :title="t.list" flush>
      <p v-if="teams.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>

      <Table v-else :label="t.list" class="min-w-[32rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[45%]">{{ t.col_name }}</th>
            <th scope="col" class="w-[30%]">{{ t.col_slug }}</th>
            <th scope="col" class="w-[25%]">{{ t.col_members }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="team in teams" :key="team.slug" :data-team="team.slug">
            <th scope="row">
              <Link
                :href="`${base}/${team.slug}`"
                class="text-primary font-medium underline-offset-4 hover:underline"
              >
                {{ team.name }}
              </Link>
            </th>
            <td>
              <code class="font-mono text-sm">{{ team.slug }}</code>
            </td>
            <td>{{ team.members_label }}</td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <PagePanel v-if="may.manage" :title="t.create">
      <form class="flex flex-col gap-5" data-testid="team-form" @submit.prevent="create">
        <FormField
          v-model="form.name"
          name="name"
          :label="t.name"
          :error="form.errors.name"
          class="max-w-xl"
          required
          maxlength="160"
        />
        <FormField
          v-model="form.slug"
          name="slug"
          :label="t.slug"
          :help="t.slug_help"
          :error="form.errors.slug"
          class="max-w-xl"
          required
          maxlength="64"
          :pattern="SLUG_PATTERN"
          autocapitalize="none"
          spellcheck="false"
        />
        <!-- RM-785 (B39-11): a refusal of this form is shown in it, not above the page. -->
        <p
          v-if="form.errors.team"
          role="alert"
          class="text-destructive text-sm"
          data-testid="create-refusal"
        >
          {{ form.errors.team }}
        </p>
        <div>
          <Button type="submit" :disabled="form.processing" data-team-create>{{ t.submit }}</Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
