<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { CircleCheck, CircleDashed, CircleX, Play, TriangleAlert } from '@lucide/vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },
  nav: { type: Object, required: true },

  // The hosts this project is served on and the identities that exist, both
  // from the server. 🛑 SPEC 8.9.3 resolves a project from the host and path,
  // so a typo gives an answer about another project — offering the real list
  // is what stops the likeliest operator error from reading as a policy bug.
  hosts: { type: Array, default: () => [] },
  identities: { type: Array, default: () => [] },
  members: { type: Array, default: () => [] },

  // What was asked, echoed back so a linked answer reopens its own question.
  asked: { type: Object, required: true },

  // 🛑 SPEC 8.12.25's sentence, decided entirely server-side. This template
  // renders it and computes nothing about access: App\Access\PolicySimulator
  // is a renderer of EffectiveAccess's answer, and a page that derived
  // "allowed" from a status code would be a third opinion.
  answer: { type: Object, default: null },

  // Why the simulator could not be asked — an identity that is absent from
  // this tenant or has been deprovisioned. Not a denial.
  refused: { type: String, default: null },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

// §8.12.21's four surfaces, shown by their identifiers, which are not copy.
const SURFACES = ['proxy', 'download', 'search', 'addons']
const PATH_EXAMPLE = '/en/latest/guide/internal.html'
// RFC 5737's documentation range: an example that is nobody's address.
const ADDRESS_EXAMPLE = '198.51.100.4'

/*
 * RM-704: a refused question is said beside its field, and the previous
 * answer is not shown under it, where it read as the answer to the new one.
 */
const errors = computed(() => usePage().props.errors ?? {})
const invalid = computed(() => Object.keys(errors.value).length > 0)

const form = reactive({
  host: props.asked.host ?? props.hosts[0]?.host ?? '',
  path: props.asked.path ?? '/',
  identity: props.asked.identity ?? 'anonymous',
  subject: props.asked.subject ?? '',
  address: props.asked.address ?? '',
  surface: props.asked.surface ?? 'proxy',
})

const subjects = computed(() =>
  form.identity === 'reader' ? props.identities : form.identity === 'member' ? props.members : [],
)

const verdict = computed(() => {
  if (props.answer === null) return null
  if (!props.answer.resolved) return 'unresolved'
  if (props.answer.decision.allowed) return 'allow'
  return props.answer.decision.challenge ? 'challenge' : 'deny'
})

/*
 * How each verdict looks. A word and an icon as well as a colour, so the
 * answer never rests on colour alone (WCAG 1.4.1).
 */
const VERDICTS = {
  allow: { classes: 'bg-success-subtle text-success', icon: CircleCheck },
  deny: { classes: 'bg-destructive-subtle text-destructive', icon: CircleX },
  challenge: { classes: 'bg-warning-subtle text-warning', icon: TriangleAlert },
  unresolved: { classes: 'bg-muted text-muted-foreground', icon: CircleDashed },
}

// A GET, so the answer is linkable: see the route's own note. `replace` keeps
// one history entry per question rather than one per keystroke of refinement.
function ask() {
  router.get(
    `/o/${props.organisation.slug}/projects/${props.project.slug}/policy/simulate`,
    {
      host: form.host,
      path: form.path,
      identity: form.identity,
      subject: form.identity === 'anonymous' ? '' : form.subject,
      address: form.address,
      surface: form.surface,
    },
    { replace: true, preserveScroll: true },
  )
}
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />
  <ProjectFrame :nav="nav" />
  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <div class="flex flex-wrap items-start gap-6">
      <!--
        🛑 RM-323: every control here is the kit's, at one height, on one
        grid. The first version sized each field by its own class and no two
        agreed, which is what the maintainer saw.
      -->
      <PagePanel :title="t.request" class="min-w-0 flex-[3_1_28rem]">
        <form class="flex flex-col gap-5" data-testid="simulator-form" @submit.prevent="ask">
          <div class="flex flex-wrap gap-4">
            <LabelledField v-slot="{ id }" :label="t.host" class="min-w-0 flex-[1_1_16rem]">
              <NativeSelect :id="id" v-model="form.host" name="host">
                <option v-for="host in hosts" :key="host.host" :value="host.host">
                  {{ host.host }}{{ host.state === 'verified' ? '' : ` (${host.state})` }}
                </option>
              </NativeSelect>
            </LabelledField>
            <LabelledField v-slot="{ id }" :label="t.path" class="min-w-0 flex-[1_1_16rem]">
              <Input
                :id="id"
                v-model="form.path"
                class="font-mono"
                name="path"
                :placeholder="PATH_EXAMPLE"
              />
            </LabelledField>
          </div>

          <div class="flex flex-wrap gap-4">
            <LabelledField v-slot="{ id }" :label="t.identity" class="min-w-0 flex-[3_1_12rem]">
              <NativeSelect :id="id" v-model="form.identity" name="identity">
                <!-- 🛑 Anonymous first and selected by default: SPEC 19/40's
                     observed failure mode is a project that is public without
                     anybody meaning it, and this is the question that catches it. -->
                <option value="anonymous">{{ t.anonymous }}</option>
                <option value="reader">{{ t.reader }}</option>
                <option value="member">{{ t.member }}</option>
              </NativeSelect>
            </LabelledField>
            <LabelledField
              v-if="form.identity !== 'anonymous'"
              v-slot="{ id }"
              :label="t.who"
              class="min-w-0 flex-[2_1_10rem]"
            >
              <NativeSelect :id="id" v-model="form.subject" name="subject">
                <option value="">{{ t.choose }}</option>
                <option v-for="subject in subjects" :key="subject.uuid" :value="subject.uuid">
                  {{ subject.label }}
                </option>
              </NativeSelect>
            </LabelledField>
            <!-- 🛑 Beside the identity, not inside it. SPEC 8.12.17 classifies
                 `ip_allowlist` as a {gate} and never an identity: being on a
                 network does not make somebody anybody. -->
            <LabelledField
              v-slot="{ id, field }"
              :label="t.address"
              :error="errors.address"
              class="min-w-0 flex-[2_1_10rem]"
            >
              <Input
                :id="id"
                v-model="form.address"
                v-bind="field"
                class="font-mono"
                name="address"
                :placeholder="ADDRESS_EXAMPLE"
              />
            </LabelledField>
          </div>

          <LabelledField v-slot="{ id, describedBy }" :label="t.surface" :help="t.surface_help">
            <div class="max-w-56">
              <NativeSelect
                :id="id"
                v-model="form.surface"
                name="surface"
                :aria-describedby="describedBy"
              >
                <!-- SPEC 8.12.21's four. `search` legitimately answers differently
                     while a project's search generation lags its policy. -->
                <option v-for="surface in SURFACES" :key="surface" :value="surface">
                  {{ surface }}
                </option>
              </NativeSelect>
            </div>
          </LabelledField>

          <div class="flex flex-wrap justify-end gap-3 border-t pt-5">
            <Button type="submit" data-testid="simulate">
              <Play aria-hidden="true" />
              {{ t.simulate }}
            </Button>
          </div>
        </form>
      </PagePanel>

      <PagePanel :title="t.result" class="min-w-0 flex-[2_1_22rem]">
        <p v-if="!answer && !refused" class="text-muted-foreground text-sm" data-testid="no-answer">
          {{ t.result_empty }}
        </p>

        <!-- 🛑 Not a denial. The simulator could not be asked, which is a
             statement about the identity and not about the policy. -->
        <PageNotice v-if="refused" tone="warning" data-testid="refused">
          {{ refused === 'identity_deprovisioned' ? t.refused_deprovisioned : t.refused_unknown }}
        </PageNotice>

        <section v-if="answer && !invalid" class="flex flex-col gap-5" data-testid="answer">
          <div
            role="status"
            :class="['flex items-start gap-3 rounded-md px-4 py-3.5', VERDICTS[verdict].classes]"
          >
            <component
              :is="VERDICTS[verdict].icon"
              class="mt-0.5 size-6 shrink-0"
              aria-hidden="true"
            />
            <div class="min-w-0">
              <p class="text-base font-bold" data-testid="verdict">
                <template v-if="verdict === 'unresolved'">{{ t.unresolved }}</template>
                <template v-else-if="verdict === 'allow'">{{ t.allowed }}</template>
                <template v-else-if="verdict === 'challenge'">
                  {{ fill(t.challenged, { status: answer.decision.status }) }}
                </template>
                <template v-else>{{ fill(t.denied, { status: answer.decision.status }) }}</template>
              </p>
              <!-- The decision header's own vocabulary, so this page and a reader's
                   own response say the same thing in the same words. -->
              <code
                class="mt-1 block font-mono text-xs break-all"
                lang="en"
                data-testid="summary"
                >{{ answer.summary }}</code
              >
            </div>
          </div>

          <dl
            v-if="answer.resolved"
            class="grid grid-cols-[minmax(7rem,auto)_1fr] gap-x-4 gap-y-2.5 text-sm [&_dd]:min-w-0 [&_dd]:break-words [&_dt]:text-muted-foreground"
          >
            <dt>{{ t.rule }}</dt>
            <dd data-testid="rule">
              <template v-if="answer.decision.rule">
                {{
                  fill(t.rule_matched, {
                    position: answer.decision.rule.position,
                    label: answer.decision.rule.label,
                    effect: answer.decision.rule.allow ? t.allow : t.deny,
                  })
                }}
              </template>
              <template v-else>
                <!-- SPEC 12.3's lattice can decide without a rule: see
                     ReaderContext::strongestLeaf(). -->
                {{ t.no_rule }}
              </template>
            </dd>

            <dt>{{ t.satisfied_by }}</dt>
            <dd data-testid="satisfied-by">
              <template v-if="answer.decision.satisfied_by">
                {{ answer.decision.satisfied_by
                }}<template v-if="answer.decision.satisfied_by_binding">
                  {{ fill(t.binding, { binding: answer.decision.satisfied_by_binding }) }}</template
                >
              </template>
              <template v-else>{{ t.nothing }}</template>
            </dd>

            <dt>{{ t.reason }}</dt>
            <dd>
              <code class="font-mono text-xs">{{ answer.decision.reason }}</code>
            </dd>

            <dt>{{ t.level }}</dt>
            <dd>
              {{
                fill(t.level_detail, {
                  required: answer.decision.required,
                  established: answer.decision.established,
                })
              }}
            </dd>

            <dt>{{ t.resolved_to }}</dt>
            <dd>{{ answer.project_slug }} · {{ answer.language }}/{{ answer.version_slug }}</dd>

            <!-- 🛑 The space SPEC 12.3's `path_patterns` are written in. An
                 operator is at least as likely to have the wrong path space as
                 the wrong rule. -->
            <dt>{{ t.policy_path }}</dt>
            <dd>
              <code class="font-mono text-xs">{{
                answer.mount_relative_path || t.mount_root
              }}</code>
            </dd>

            <dt>{{ t.routed_by }}</dt>
            <dd>
              <code class="font-mono text-xs">{{ answer.route_rule }}</code>
            </dd>

            <template v-if="answer.identity_label">
              <dt>{{ t.identity_label }}</dt>
              <dd>
                {{ answer.identity_label
                }}<template v-if="answer.identity_groups.length">
                  {{ fill(t.groups, { groups: answer.identity_groups.join(', ') })
                  }}<span v-if="answer.identity_groups_lapsed" class="text-warning">
                    {{ t.groups_lapsed }}</span
                  ></template
                >
              </dd>
            </template>

            <dt>{{ t.publicly_cacheable }}</dt>
            <dd>{{ answer.decision.publicly_cacheable ? t.yes : t.no }}</dd>

            <!-- SPEC 8.24.7: exposure first, then the decision, for an agent
                 acting as this identity. -->
            <template v-if="answer.agent">
              <dt>{{ t.as_an_agent }}</dt>
              <dd data-testid="as-an-agent">
                {{
                  fill(t['agent_' + answer.agent.state], {
                    organisation: answer.agent.organisation_access,
                    project: answer.agent.project_exposure,
                  })
                }}
              </dd>
            </template>
          </dl>

          <dl
            v-else
            class="grid grid-cols-[minmax(7rem,auto)_1fr] gap-x-4 gap-y-2.5 text-sm [&_dd]:min-w-0 [&_dd]:break-words [&_dt]:text-muted-foreground"
          >
            <dt>{{ t.routed_by }}</dt>
            <dd>
              <code class="font-mono text-xs">{{ answer.route_rule }}</code>
            </dd>
            <template v-if="answer.redirect_to">
              <dt>{{ t.redirects_to }}</dt>
              <!-- 🛑 Reported, not followed: following it would answer about a
                   different URL and label the answer with this one. -->
              <dd>
                <code class="font-mono text-xs">{{ answer.redirect_to }}</code>
              </dd>
            </template>
            <template v-if="answer.rejection">
              <dt>{{ t.because }}</dt>
              <dd>
                <code class="font-mono text-xs">{{ answer.rejection }}</code>
              </dd>
            </template>
          </dl>

          <!--
            🛑 SPEC 8.12.25 is only useful if the operator can tell two denials
            apart: "your policy refuses this identity" and "this identity was never
            the one that rule is for". SPEC 9.1.4 stores a share link's and a reader
            token's secret hashed, so no simulation can establish those leaves —
            and saying so is the honest answer, not hand-building the leaf.
          -->
          <p
            v-if="answer.unsimulatable.length"
            class="bg-warning-subtle text-warning rounded-md p-4 text-sm"
            data-testid="unsimulatable"
          >
            {{ t.unsimulatable_before }}
            <strong>{{ answer.unsimulatable.join(', ') }}</strong>{{ t.unsimulatable_after }}
          </p>

          <!-- A shadow rule is the next edit's behaviour, visible before the edit —
               which is the same reachability SPEC 8.12.22's nightly linter watches. -->
          <p
            v-if="answer.resolved && answer.decision.shadow_rule"
            class="bg-primary-subtle text-foreground rounded-md p-4 text-sm"
            data-testid="shadow-rule"
          >
            {{
              fill(t.shadow_rule, {
                position: answer.decision.shadow_rule.position,
                label: answer.decision.shadow_rule.label,
                effect: answer.decision.shadow_rule.allow ? t.allow : t.deny,
              })
            }}
          </p>
        </section>
      </PagePanel>
    </div>
  </PageBody>
</template>
