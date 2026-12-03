-- Copyright (C) 2026 Orboni <support@orboni.com>
--
-- This program is free software; you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation; either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program. If not, see <https://www.gnu.org/licenses/>.

-- One row for each invoice or order a customer opened an Orboni page for: its pages, the last state
-- taken from each, the step its payment reached, the webhook events taken and its next read-backs.

CREATE TABLE llx_orboni_payment
(
  rowid           integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity          integer DEFAULT 1 NOT NULL,
  element         varchar(32) NOT NULL,                   -- facture or commande
  fk_object       integer NOT NULL,                       -- the invoice's or order's id
  ref             varchar(128) DEFAULT '' NOT NULL,       -- its reference when its last page was made
  token           varchar(32) NOT NULL,                   -- in the way back from Orboni's page
  instance_key    varchar(16) NOT NULL,                   -- in its idempotency keys
  site_key        varchar(16) NOT NULL,                   -- this Dolibarr and entity, in its pages' metadata
  base_url        varchar(255) DEFAULT '' NOT NULL,       -- the module's public address when it was made
  session_id      varchar(128) DEFAULT '' NOT NULL,       -- its newest page
  sessions        text,                                   -- JSON: every page made for it
  amount          bigint DEFAULT 0 NOT NULL,              -- the newest page's, in the currency's smallest unit
  currency        varchar(3) DEFAULT '' NOT NULL,
  attempt         integer DEFAULT 0 NOT NULL,
  expires_at      bigint DEFAULT 0 NOT NULL,
  states          text,                                   -- JSON: session id => "status:payment_status" applied
  step            varchar(160) DEFAULT '' NOT NULL,       -- "paying cs_…", "paid cs_…", "reversing cs_…", "reversed cs_…", "manual cs_…"
  fk_paiement     integer,                                -- the payment this module recorded
  fk_facture      integer,                                -- the invoice it paid
  events          text,                                   -- JSON: webhook event ids taken
  checks          text,                                   -- JSON: unix times of its read-backs
  next_check      bigint DEFAULT 0 NOT NULL,
  said            text,                                   -- JSON: what the merchant was told once
  date_creation   datetime NOT NULL,
  tms             timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
