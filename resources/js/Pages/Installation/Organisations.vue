<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Every organisation on the installation, and the form that creates one
  (RM-321). `AllOrganisationsController` decides who gets here, and
  the person who creates an organisation becomes its administrator, so the
  redirect that follows opens it. The list is paged and searchable: an
  installation can hold hundreds of organisations.

  RM-331: the organisations that exist come first. The form opens in a dialog
  from the button in the heading, and stays open with its errors when the
  server refuses it.
-->
<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/Components/ui/dialog'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisations: { type: Array, default: () => [] },
  pages: { type: Object, default: () => ({ current: 1, last: 1, total: 0 }) },
  search: { type: String, default: '' },
  timezones: { type: Array, default: () => [] },
  status: { type: String, default: null },
  t: { type: Object, required: true },
})

const creating = ref(false)
const form = useForm({ name: '', slug: '', default_timezone: 'UTC' })
const create = () =>
  form.post('/installation/organisations', {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => (creating.value = false),
  })

// A refusal is shown where it can be read, even if the dialog was closed.
watch(
  () => Object.keys(form.errors).length,
  (errors) => {
    if (errors > 0) creating.value = true
  },
)

const query = ref(props.search)
const find = () =>
  router.get('/installation/organisations', query.value ? { q: query.value } : {}, {
    preserveState: true,
  })
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro">
      <Dialog v-model:open="creating">
        <DialogTrigger as-child>
          <Button type="button" data-organisation-create-open>{{ t.create_open }}</Button>
        </DialogTrigger>
        <DialogContent :close-label="t.close" class="sm:max-w-xl">
          <DialogHeader>
            <DialogTitle>{{ t.create_title }}</DialogTitle>
            <DialogDescription>{{ t.create_intro }}</DialogDescription>
          </DialogHeader>
          <form
            class="flex flex-col gap-4"
            data-testid="organisation-create-form"
            @submit.prevent="create"
          >
            <FormField
              v-model="form.name"
              name="name"
              :label="t.name"
              :error="form.errors.name"
              required
              maxlength="255"
              autocomplete="off"
            />
            <FormField
              v-model="form.slug"
              name="slug"
              :label="t.slug"
              :help="t.slug_help"
              :error="form.errors.slug"
              required
              maxlength="64"
              autocomplete="off"
              spellcheck="false"
            />
            <LabelledField
              id="default_timezone"
              v-slot="{ field }"
              :label="t.timezone"
              :help="t.timezone_help"
              :error="form.errors.default_timezone"
            >
              <NativeSelect
                v-bind="field"
                v-model="form.default_timezone"
                name="default_timezone"
                required
              >
                <option v-for="zone in timezones" :key="zone" :value="zone">{{ zone }}</option>
              </NativeSelect>
            </LabelledField>
            <div>
              <Button type="submit" :disabled="form.processing" data-organisation-create>
                {{ t.create }}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </PageHeader>

    <PageNotice v-if="status" tone="success" data-testid="organisations-status">
      {{ status }}
    </PageNotice>

    <PagePanel :title="t.list" flush>
      <form
        class="flex flex-wrap items-end gap-3 border-b p-5"
        role="search"
        data-testid="organisation-search"
        @submit.prevent="find"
      >
        <FormField
          v-model="query"
          class="min-w-0 flex-[1_1_16rem]"
          name="q"
          type="search"
          :label="t.search"
          maxlength="255"
          autocomplete="off"
        />
        <Button type="submit" variant="outline">{{ t.search_submit }}</Button>
        <Button v-if="search" variant="ghost" as-child>
          <Link href="/installation/organisations" data-organisation-search-clear>
            {{ t.search_clear }}
          </Link>
        </Button>
      </form>
      <p v-if="organisations.length === 0 && search" class="text-muted-foreground p-5">
        {{ fill(t.no_match, { search }) }}
      </p>
      <p v-else-if="organisations.length === 0" class="text-muted-foreground p-5">
        {{ t.empty }}
      </p>
      <Table v-else :label="t.list" class="min-w-[40rem]">
        <thead>
          <tr>
            <th scope="col">{{ t.col_name }}</th>
            <th scope="col" class="text-right">{{ t.col_projects }}</th>
            <th scope="col">{{ t.col_timezone }}</th>
            <th scope="col">{{ t.col_created }}</th>
            <th scope="col">
              <span class="sr-only">{{ t.open }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="organisation in organisations"
            :key="organisation.id"
            :data-organisation="organisation.slug"
          >
            <th scope="row">
              <span class="block font-semibold">{{ organisation.name }}</span>
              <code class="text-muted-foreground block font-mono text-sm font-normal break-all">{{
                organisation.slug
              }}</code>
            </th>
            <td class="text-right tabular-nums">{{ organisation.projects }}</td>
            <td>{{ organisation.timezone }}</td>
            <td>{{ organisation.created_at }}</td>
            <td class="text-right">
              <Button as-child variant="outline" size="sm">
                <Link
                  :href="`/o/${organisation.slug}`"
                  :aria-label="fill(t.open_label, { name: organisation.name })"
                >
                  {{ t.open }}
                </Link>
              </Button>
            </td>
          </tr>
        </tbody>
      </Table>
      <nav
        v-if="pages.total > 0"
        class="flex flex-wrap items-center justify-between gap-3 border-t p-5"
        :aria-label="t.pages_label"
        data-testid="organisation-pages"
      >
        <p class="text-muted-foreground text-sm">{{ fill(t.page_of, pages) }}</p>
        <div v-if="pages.last > 1" class="flex gap-2">
          <Button v-if="pages.previous" variant="outline" as-child>
            <Link :href="pages.previous" data-organisations-previous>{{ t.previous }}</Link>
          </Button>
          <Button v-if="pages.next" variant="outline" as-child>
            <Link :href="pages.next" data-organisations-next>{{ t.next }}</Link>
          </Button>
        </div>
      </nav>
    </PagePanel>
  </PageBody>
</template>
