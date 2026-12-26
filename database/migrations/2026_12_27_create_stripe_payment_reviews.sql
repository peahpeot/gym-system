-- Stripe payments refused by the webhook, kept for admin review.
-- One row per Checkout Session (unique), so Stripe retries never create duplicates.
-- Safe to run more than once.
CREATE TABLE IF NOT EXISTS `stripe_payment_reviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `stripe_session_id` varchar(255) NOT NULL,
  `stripe_payment_id` int(11) DEFAULT NULL,
  `member_id` int(11) DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `currency` varchar(10) DEFAULT NULL,
  `payment_intent_id` varchar(255) DEFAULT NULL,
  `event_id` varchar(255) DEFAULT NULL,
  `event_type` varchar(100) DEFAULT NULL,
  `reason` varchar(500) NOT NULL,
  `status` enum('Open','Retry','Resolved') NOT NULL DEFAULT 'Open',
  `resolution` enum('Refunded','Dismissed','Processed') DEFAULT NULL,
  `resolution_note` varchar(500) DEFAULT NULL,
  `occurrences` int(11) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_seen_at` datetime DEFAULT NULL,
  `resolved_by` int(11) DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stripe_review_session` (`stripe_session_id`),
  KEY `idx_stripe_review_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
