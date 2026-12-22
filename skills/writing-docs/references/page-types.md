# Page types

Read the section for your page. Each one gives the parts in order, a skeleton, and what goes wrong. Fill in what is in `<angle brackets>`, and leave out a part that does not apply.

| Page type | Words of prose | The reader reaches the point |
|---|---|---|
| Landing page | Under 400 | On the first screen |
| Concept page | 600 to 1,500 | In the first paragraph |
| Feature guide | 800 to 2,000 | First steps within two screens |
| Quickstart | 300 to 900 | First step after three sentences |
| Tutorial | 1,500 to 2,500 | First action within 200 words |
| How-to guide | 200 to 800 | Steps within three sentences |
| Reference page | As long as completeness needs | At the entry |
| Troubleshooting page | 50 to 200 for each entry | In the first sentence of the entry |

## Landing page

It sends readers to the right page. It does not teach.

1. **What the product does**, in one or two sentences, for this reader.
2. **Two to four ways in**, by situation: "New to Ferry?", "Something not working?" Readers recognise their situation faster than a page title.
3. **A section for each area**, named after what readers do there. Give every link a line that says what it is for.
4. **Reference and help.**

```markdown
# <Product> user guide

<Product> <does what> for <whom>.

## Start here

- **<Situation?>** [<Page title>](…): <what the reader gets, and how long it takes>.
- **<Situation?>** [<Page title>](…): <result>.

## <What readers do in this area>

- [<Page title>](…): <what the page helps them do>.
```

**What goes wrong:** marketing copy, links with no description, and paragraphs.

## Concept page

It explains what a thing is, why it exists and how it works.

1. **The idea in one sentence**, with its name in bold, and why it matters. For a newcomer, two sentences of a situation they know can come first.
2. **What the page covers**, and where to go to do the task instead.
3. **What it is**, then **how it works**, simplest part first, with an example that runs through the page.
4. **How it differs** from what it is often confused with, and the price of each choice.
5. **A rule for choosing**, in one bold sentence, if the reader has a choice.
6. **Next:** the page that puts the idea to use.

```markdown
# <Concept>

**<Concept>** is <definition in everyday words>. <Why it matters to the reader.> To <do the related task>, see [<How-to title>](…).

## How <concept> works

<The simplest true account, then the detail. Use the page's example.>

## <Concept> or <neighbour>

| | <Concept> | <Neighbour> |
|---|---|---|
| <Attribute> | <…> | <…> |

**<The rule for choosing, in one sentence.>**

## Next

<One sentence that leads to the page that uses the idea.>
```

**What goes wrong:** steps creep in, a term is explained with another unexplained term, and the page opens with history.

## Feature guide

It gives one feature's idea, what the reader needs, and its main tasks.

1. **What the feature is**, who the page is for, and what it covers.
2. **Links for readers in the wrong place.**
3. **Before you start:** the plan, the role, the settings, and where to check each.
4. **How it works**, in a few bullets. Past 200 words, make it a concept page.
5. **A section for each task**, headed with a verb.
6. **Options**, in a list or a table.
7. **When to use something else**, and the **limits**, as numbers.
8. **Next steps.**

```markdown
# <Feature>

<Feature> <definition>. This page is for <reader>. It covers <scope>. If you want to <other goal>, see [<Page>](…).

## Before you start

- **<Plan or role>:** <what is needed, and where to check it>

## <Verb> <object>

<Purpose, in one sentence.>

1. <Place, then action.>
2. <Action. What the reader sees.>

## Limits

- <Limit, with its number and unit, and what happens beyond it.>

## Next steps

- [<Page>](…): <what the reader does there>
```

**What goes wrong:** what the reader needs is hidden after the steps, and limits are vague ("large files may fail").

## Quickstart

It is the shortest path from nothing to one working result, in 5 to 15 minutes. Make every choice for the reader.

1. **What they will have**, and how long it takes.
2. **Before you start:** the minimum.
3. **Three to six steps**, headed "Step 1:" and a verb. Each has its action and its result.
4. **Check that it worked.**
5. **Next steps**, including the page that explains what they did.

```markdown
# Get started with <product>

In this guide, you <result>. It takes about <N> minutes.

## Before you start

- <What is needed>

## Step 1: <Verb phrase>

<The action. The result to expect.>

## Check that it worked

<One check, and what success looks like.>

## Next steps

- [<Page>](…): <what the reader does there>
```

**What goes wrong:** a tour of the options, and steps that work on one system only without saying so.

## Tutorial

It teaches a newcomer by having them finish something real. Every step leaves them with one more idea.

1. **What they will learn**, as things they can do.
2. **A situation**, the problem in it, and the idea that solves it.
3. **Before you start**, including what they do not need, and how their results may differ.
4. **Steps.** For each: why, the action, the result, what each part did, and the idea it shows.
5. **Clean up.**
6. **What you learned**, and what the result still cannot do.
7. **Next:** the problem that is left, and the page that solves it.

```markdown
# <What the reader does>

<Level> · <N> minutes · Checked against version <version>

## What you will learn

- <Verb> <result>

<A situation, and the problem in it. The idea that solves it, in **bold**.>

## Before you start

- <What is needed>

## Step 1: <Goal>

<Why, in one sentence. The action. The real output.>

- **`<part>`**: <what it did>

<The idea this shows.>

## Clean up

<How to remove what was made.>

## What you learned

- **<Action>**: <the idea it taught>

## Next

<The problem that is left, and the page that solves it.>
```

**What goes wrong:** more than 150 words before the next action, output nobody explains, and steps nobody ran. Run every step in order, from a clean start, before you publish it.

## How-to guide

It takes a reader who knows the basics through one task.

1. **What this achieves**, and when to do it if that is not plain.
2. **Before you begin.**
3. **The steps.**
4. **How to check it worked.**
5. **Variations** and **limits**, each in a short section.
6. **Problems:** the symptom, the cause, the fix.
7. **Related tasks.**

```markdown
# <Verb> <object>

<What this achieves.> <When to do it.>

## Before you begin

- <What is needed>

## <Verb> <object>

1. <Place, then action.>
2. <Action. The result.>

To check that it worked, <check>.

## Related tasks

- [<Page>](…): <what it is for>
```

**What goes wrong:** background before the steps, and several unrelated tasks on one page.

## Reference page

It gives complete, exact facts to look up. [Reference pages](reference-pages.md) has the patterns.

## Troubleshooting page

Its reader is stuck and in a hurry. Each entry works on its own.

1. **What the page covers**, and the quickest check if one mends many problems.
2. **An entry for each symptom:** a heading in the reader's words or the exact message, the likeliest cause, the fix, and how to tell it is fixed.
3. **Get help:** what to collect first, and where to ask.

```markdown
# Troubleshoot <area>

## <The symptom, or the exact message>

**Cause:** <the likeliest one>.

**Fix:** <steps, and how to tell it is fixed>. If that does not fix it, <what to try next>.

## Get help

Collect these first:

- <The version or the log, and where to find it>
```

**What goes wrong:** headings that name a cause the reader cannot know yet, and fixes such as "check your settings".

## Questions and answers

Use such a page rarely. A question about doing something belongs in a how-to guide, and one about how something works belongs in a concept page. Keep it for short facts that fit nowhere else, such as prices or compatibility. Answer in the first sentence.
