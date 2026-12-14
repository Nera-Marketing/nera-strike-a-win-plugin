# 0043. Ticket type "1" picks the lowest free numbers, in order

Status: accepted (2026-12-10).

## Context

Lottery for WooCommerce labels its ticket number types "1" Random, "2" Sequential and
"3" Shuffled (`get_ticket_number_type()`). Strike A Win mints its own numbers in
`Nera_SAW_Ticket_Award::pick_numbers()`, and since the first release it has read type
"1" as in-order: the lowest free numbers, in order. Types "2" and "3" get random free
numbers. The seeder sets "1" on demo competitions for that reason.

## Decision

Keep this mapping. Competitions already running hand out numbers this way, and
changing it now would change the numbers players get mid-competition.

## Consequences

- An admin who picks "Random" in Lottery gets in-order numbers from a quiz run, and
  "Sequential" gets random ones. This is known and accepted.
- Code that branches on `_lty_ticket_number_type` cites this ADR instead of Lottery's
  `is_automatic_sequential_ticket()` / `is_automatic_random_ticket()`.
