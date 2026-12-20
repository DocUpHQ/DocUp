# Accessibility statement

We want everyone to be able to use DocUp: the people who manage documentation
with it, and the people who read what they publish.

This statement covers DocUp itself. The documentation on a DocUp site belongs to
the organisation that publishes it. Ask that organisation about its content.

## What you can do

- Use every control with a keyboard alone, and see where you are.
- Zoom to 400%, or use a phone-sized screen, without scrolling sideways.
- Use a light or dark colour scheme.
- Stay signed in when you need longer: the dashboard asks before its idle
  sign-out. Everyone is signed out 12 hours after signing in, for security, and
  the dashboard says so ten minutes before.

## How accessible DocUp is

DocUp partly meets level AA of the Web Content Accessibility Guidelines (WCAG)
2.2. These parts do not meet it yet:

- If an organisation lets DocUp replace its own search box, moving to that box
  opens DocUp's search.
- An organisation can choose theme colours with too little contrast. DocUp warns
  it, and refuses the worst unless an administrator overrides that. API
  reference pages, drawn by ReDoc or Swagger UI, also have muted labels and
  secondary text below the guideline, in the viewer's own styles.
- On API reference pages drawn by Swagger UI, the links to each operation are
  smaller than 24 by 24 pixels.
- On API reference pages drawn by Swagger UI, each operation's expand button
  has a link inside it, which some screen readers announce oddly.

The [accessibility conformance report](accessibility-report.md) goes through
every criterion.

## How we checked

We check DocUp ourselves. Automated tests in real browsers run on every change,
and we read each page's code against the guidelines.

## Tell us about a problem

Write to <accessibility@docup.co.uk>. Tell us the page, what went wrong, and the
browser and assistive technology you use.

Prepared on 17 December 2026.
