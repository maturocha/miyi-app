/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
DROP TABLE IF EXISTS `account_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `account_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned NOT NULL,
  `type` varchar(50) NOT NULL,
  `direction` varchar(20) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `balance_at_entry` decimal(12,2) DEFAULT NULL,
  `occurred_at` datetime NOT NULL,
  `notes` text DEFAULT NULL,
  `source_type` varchar(191) DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `created_by_user_id` int(10) unsigned DEFAULT NULL,
  `validation_status` varchar(32) NOT NULL DEFAULT 'not_validated',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `idempotency_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `account_entries_creator_idempotency_unique` (`created_by_user_id`,`idempotency_key`),
  KEY `account_entries_customer_occurred_idx` (`customer_id`,`occurred_at`),
  KEY `account_entries_source_idx` (`source_type`,`source_id`),
  KEY `account_entries_type_dir_occurred_idx` (`type`,`direction`,`occurred_at`),
  KEY `account_entries_occurred_idx` (`occurred_at`),
  CONSTRAINT `account_entries_created_by_user_id_foreign` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `account_entries_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `account_entry_payment_methods`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `account_entry_payment_methods` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `account_entry_id` bigint(20) unsigned NOT NULL,
  `payment_method` varchar(50) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_reference` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `account_entry_payment_methods_entry_idx` (`account_entry_id`),
  KEY `account_entry_payment_methods_method_idx` (`payment_method`),
  CONSTRAINT `account_entry_payment_methods_account_entry_id_foreign` FOREIGN KEY (`account_entry_id`) REFERENCES `account_entries` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `categories` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `slug` varchar(191) DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `customers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `cuit` varchar(191) DEFAULT NULL,
  `name` varchar(191) NOT NULL,
  `fullname` varchar(191) DEFAULT NULL,
  `email` varchar(191) DEFAULT NULL,
  `address` varchar(191) NOT NULL,
  `time_visit` varchar(191) DEFAULT NULL,
  `lat` varchar(191) DEFAULT NULL,
  `long` varchar(191) DEFAULT NULL,
  `cellphone` varchar(191) NOT NULL,
  `telephone` varchar(191) DEFAULT NULL,
  `birthday` date DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `id_neighborhood` int(10) unsigned DEFAULT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'mayorista',
  `current_balance` decimal(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `customers_id_neighborhood_foreign` (`id_neighborhood`),
  CONSTRAINT `customers_id_neighborhood_foreign` FOREIGN KEY (`id_neighborhood`) REFERENCES `neighborhoods` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `deliveries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `deliveries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_date` date NOT NULL,
  `status` varchar(50) NOT NULL DEFAULT 'not_started',
  `owner_user_id` int(10) unsigned NOT NULL,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `expenses_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `expenses_notes` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `deliveries_status_idx` (`status`),
  KEY `deliveries_owner_date_idx` (`owner_user_id`,`delivery_date`),
  CONSTRAINT `deliveries_owner_user_id_foreign` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `delivery_order_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_order_payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_order_id` bigint(20) unsigned NOT NULL,
  `payment_method` varchar(50) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_reference` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `delivery_order_payments_delivery_order_idx` (`delivery_order_id`),
  CONSTRAINT `delivery_order_payments_delivery_order_id_foreign` FOREIGN KEY (`delivery_order_id`) REFERENCES `delivery_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `delivery_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_id` bigint(20) unsigned NOT NULL,
  `order_id` int(10) unsigned NOT NULL,
  `sequence` int(11) DEFAULT 0,
  `delivery_status` varchar(50) DEFAULT 'untouched',
  `collected_amount` decimal(12,2) DEFAULT 0.00,
  `payment_method` varchar(50) DEFAULT NULL,
  `payment_reference` varchar(191) DEFAULT NULL,
  `observations` text DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `failure_reason` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `delivery_orders_unique` (`delivery_id`,`order_id`),
  KEY `delivery_orders_order_idx` (`order_id`),
  KEY `delivery_orders_delivery_sequence_idx` (`delivery_id`,`sequence`),
  CONSTRAINT `delivery_orders_delivery_id_foreign` FOREIGN KEY (`delivery_id`) REFERENCES `deliveries` (`id`) ON DELETE CASCADE,
  CONSTRAINT `delivery_orders_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `expenses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `expenses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `category` varchar(50) NOT NULL,
  `payment_method` varchar(50) NOT NULL,
  `notes` text DEFAULT NULL,
  `delivery_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `expenses_user_id_foreign` (`user_id`),
  KEY `expenses_date_idx` (`date`),
  KEY `expenses_delivery_date_idx` (`delivery_id`,`date`),
  CONSTRAINT `expenses_delivery_id_foreign` FOREIGN KEY (`delivery_id`) REFERENCES `deliveries` (`id`) ON DELETE CASCADE,
  CONSTRAINT `expenses_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `images` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `filename` varchar(191) NOT NULL,
  `path` varchar(191) NOT NULL,
  `url` varchar(191) DEFAULT NULL,
  `id_product` int(10) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `images_id_product_foreign` (`id_product`),
  CONSTRAINT `images_id_product_foreign` FOREIGN KEY (`id_product`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(191) NOT NULL,
  `batch` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `neighborhoods`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `neighborhoods` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `id_zone` int(10) unsigned NOT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `neighborhoods_id_zone_foreign` (`id_zone`),
  CONSTRAINT `neighborhoods_id_zone_foreign` FOREIGN KEY (`id_zone`) REFERENCES `zones` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `options`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `options` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `key` varchar(191) NOT NULL,
  `value` longtext NOT NULL,
  `type` varchar(191) DEFAULT NULL,
  `order` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `order_details`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_details` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `id_order` int(10) unsigned NOT NULL,
  `id_product` int(10) unsigned NOT NULL,
  `promotion_id` bigint(20) unsigned DEFAULT NULL,
  `promotion_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`promotion_snapshot`)),
  `quantity` decimal(8,2) NOT NULL,
  `discount` decimal(5,2) NOT NULL DEFAULT 0.00,
  `weight` decimal(4,2) DEFAULT NULL,
  `price_unit` double unsigned NOT NULL,
  `price_final` double unsigned NOT NULL,
  `cost_unit` decimal(12,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `order_details_id_order_foreign` (`id_order`),
  KEY `order_details_id_product_foreign` (`id_product`),
  KEY `order_details_promotion_id_foreign` (`promotion_id`),
  CONSTRAINT `order_details_id_order_foreign` FOREIGN KEY (`id_order`) REFERENCES `orders` (`id`),
  CONSTRAINT `order_details_id_product_foreign` FOREIGN KEY (`id_product`) REFERENCES `products` (`id`),
  CONSTRAINT `order_details_promotion_id_foreign` FOREIGN KEY (`promotion_id`) REFERENCES `promotions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `orders` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `reference_code` varchar(191) DEFAULT NULL,
  `id_user` int(10) unsigned NOT NULL,
  `id_customer` int(10) unsigned DEFAULT NULL,
  `total` double NOT NULL DEFAULT 0,
  `notes` varchar(191) DEFAULT NULL,
  `discount` decimal(5,2) NOT NULL DEFAULT 0.00,
  `afip` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `delivered_status` tinyint(1) NOT NULL DEFAULT 0,
  `print_status` tinyint(1) NOT NULL DEFAULT 0,
  `total_bruto` double NOT NULL DEFAULT 0,
  `delivery_cost` double NOT NULL DEFAULT 0,
  `payment_method` enum('deb','cred','trans','ef','mp','otro') DEFAULT NULL,
  `status` varchar(50) NOT NULL DEFAULT 'in_process',
  PRIMARY KEY (`id`),
  KEY `orders_id_user_foreign` (`id_user`),
  KEY `orders_id_customer_foreign` (`id_customer`),
  KEY `orders_status_idx` (`status`),
  KEY `orders_user_date_id_idx` (`id_user`,`date`,`id`),
  KEY `orders_date_id_idx` (`date`,`id`),
  CONSTRAINT `orders_id_customer_foreign` FOREIGN KEY (`id_customer`) REFERENCES `customers` (`id`),
  CONSTRAINT `orders_id_user_foreign` FOREIGN KEY (`id_user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `password_resets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `password_resets` (
  `email` varchar(191) NOT NULL,
  `token` varchar(191) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  KEY `password_resets_email_index` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `product_prices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_prices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_product` int(10) unsigned NOT NULL,
  `price_purchase` decimal(12,2) NOT NULL DEFAULT 0.00,
  `percentage_min` decimal(5,2) NOT NULL DEFAULT 0.00,
  `percentage_may` decimal(5,2) NOT NULL DEFAULT 0.00,
  `price_min` decimal(12,2) NOT NULL DEFAULT 0.00,
  `price_unit` decimal(12,2) NOT NULL DEFAULT 0.00,
  `valid_from` datetime NOT NULL,
  `source` varchar(20) NOT NULL,
  `is_approximate` tinyint(1) NOT NULL DEFAULT 0,
  `id_user` int(10) unsigned DEFAULT NULL,
  `id_stock_detail` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_prices_id_product_valid_from_index` (`id_product`,`valid_from`),
  KEY `product_prices_id_stock_detail_index` (`id_stock_detail`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `products` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `barcode` varchar(191) DEFAULT NULL,
  `name` varchar(191) NOT NULL,
  `description` varchar(191) DEFAULT NULL,
  `price_unit` double(8,2) NOT NULL,
  `interval_quantity` decimal(4,2) NOT NULL DEFAULT 1.00,
  `stock` int(11) NOT NULL DEFAULT 0,
  `own_product` tinyint(1) NOT NULL DEFAULT 1,
  `no_stock` tinyint(1) NOT NULL DEFAULT 0,
  `id_category` int(10) unsigned NOT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `code_miyi` varchar(191) DEFAULT NULL,
  `price_purchase` double(8,2) NOT NULL,
  `percentage_may` double(4,2) DEFAULT NULL,
  `percentage_min` double(4,2) DEFAULT NULL,
  `price_min` double(8,2) NOT NULL,
  `bulto` double NOT NULL DEFAULT 1,
  `show_store` tinyint(1) NOT NULL DEFAULT 1,
  `min_stock` int(11) NOT NULL DEFAULT 10,
  `type_product` char(191) NOT NULL DEFAULT 'u',
  PRIMARY KEY (`id`),
  KEY `products_id_category_foreign` (`id_category`),
  CONSTRAINT `products_id_category_foreign` FOREIGN KEY (`id_category`) REFERENCES `categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `promotion_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `promotion_products` (
  `promotion_id` bigint(20) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`promotion_id`,`product_id`),
  KEY `promotion_products_product_id_index` (`product_id`),
  CONSTRAINT `promotion_products_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `promotion_products_promotion_id_foreign` FOREIGN KEY (`promotion_id`) REFERENCES `promotions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `promotions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `promotions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `type` varchar(50) NOT NULL,
  `params` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '{}' CHECK (json_valid(`params`)),
  `starts_at` date NOT NULL,
  `ends_at` date DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `priority` int(11) NOT NULL DEFAULT 100,
  `exclusive` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `promos_active_dates_idx` (`is_active`,`starts_at`,`ends_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `providers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `providers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `cuit` varchar(191) DEFAULT NULL,
  `fullname` varchar(191) NOT NULL,
  `enterprise` varchar(191) DEFAULT NULL,
  `email` varchar(191) DEFAULT NULL,
  `address` varchar(191) DEFAULT NULL,
  `cellphone` varchar(191) DEFAULT NULL,
  `telephone` varchar(191) DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `key` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `roles_key_unique` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stock_details`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_details` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `id_stock` int(10) unsigned NOT NULL,
  `id_product` int(10) unsigned NOT NULL,
  `quantity` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `price_purchase` double(8,2) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `bulto_reference` varchar(191) DEFAULT NULL,
  `id_provider` int(10) unsigned DEFAULT NULL,
  `update_base_price` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stock_details_id_stock_foreign` (`id_stock`),
  KEY `stock_details_id_product_foreign` (`id_product`),
  KEY `stock_details_id_provider_foreign` (`id_provider`),
  CONSTRAINT `stock_details_id_product_foreign` FOREIGN KEY (`id_product`) REFERENCES `products` (`id`),
  CONSTRAINT `stock_details_id_provider_foreign` FOREIGN KEY (`id_provider`) REFERENCES `providers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `stock_details_id_stock_foreign` FOREIGN KEY (`id_stock`) REFERENCES `stocks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stocks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stocks` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `id_user` int(10) unsigned NOT NULL,
  `type` enum('in','out','ret') NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stocks_id_user_foreign` (`id_user`),
  CONSTRAINT `stocks_id_user_foreign` FOREIGN KEY (`id_user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `email` varchar(191) NOT NULL,
  `cel` varchar(191) DEFAULT NULL,
  `password` varchar(191) NOT NULL,
  `remember_token` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `role_id` int(10) unsigned DEFAULT NULL,
  `last_signin` timestamp NULL DEFAULT NULL,
  `auth_token` text DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `110166_5a66181c209fb` (`role_id`),
  CONSTRAINT `users_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `zones`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `zones` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `code` varchar(191) DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

INSERT INTO `migrations` VALUES (1,'2014_10_12_100000_create_password_resets_table',1);
INSERT INTO `migrations` VALUES (2,'2018_01_22_185759_create_1516640279_roles_table',1);
INSERT INTO `migrations` VALUES (3,'2018_01_22_185803_create_1516640282_users_table',1);
INSERT INTO `migrations` VALUES (4,'2018_01_22_185804_add_5a66181e1a42f_relationships_to_user_table',1);
INSERT INTO `migrations` VALUES (5,'2019_08_02_065154_create_categories_table',1);
INSERT INTO `migrations` VALUES (6,'2019_08_02_070016_create_products_table',1);
INSERT INTO `migrations` VALUES (7,'2019_08_02_073741_create_stocks_table',1);
INSERT INTO `migrations` VALUES (8,'2019_08_02_074114_create_stock_details_table',1);
INSERT INTO `migrations` VALUES (9,'2020_01_01_000000_create_customers_table',1);
INSERT INTO `migrations` VALUES (10,'2020_01_01_094335_create_orders_table',1);
INSERT INTO `migrations` VALUES (11,'2020_01_01_100745_create_order_details_table',1);
INSERT INTO `migrations` VALUES (12,'2020_01_02_110936_create_trigger_update_stock',1);
INSERT INTO `migrations` VALUES (13,'2020_04_16_110936_create_trigger_own_product',2);
INSERT INTO `migrations` VALUES (14,'2020_05_16_193529_create_options_table',3);
INSERT INTO `migrations` VALUES (15,'2020_06_13_034916_alter_quantity_type_order_details_table',4);
INSERT INTO `migrations` VALUES (18,'2020_07_12_162606_alter_products_table',5);
INSERT INTO `migrations` VALUES (19,'2020_08_11_164216_alter_type_price_order_details',6);
INSERT INTO `migrations` VALUES (20,'2020_09_05_031035_alter_quantity_order_details',7);
INSERT INTO `migrations` VALUES (21,'2020_10_31_040731_create_zones_table',8);
INSERT INTO `migrations` VALUES (22,'2020_10_31_040827_create_neighborhoods_table',8);
INSERT INTO `migrations` VALUES (23,'2020_10_31_041611_alter_customers_table',8);
INSERT INTO `migrations` VALUES (24,'2020_11_15_140204_create_images_table',9);
INSERT INTO `migrations` VALUES (25,'2021_01_06_033032_create_providers_table',10);
INSERT INTO `migrations` VALUES (26,'2021_01_06_142052_add_info_stock_details_table',10);
INSERT INTO `migrations` VALUES (27,'2021_01_06_143131_add_status_deliver_order_table',10);
INSERT INTO `migrations` VALUES (28,'2021_01_06_145115_add_min_stock_products_table',10);
INSERT INTO `migrations` VALUES (29,'2021_01_07_161310_create_trigger_update_purchase_price',11);
INSERT INTO `migrations` VALUES (30,'2021_01_22_173747_add_slug_to_category',12);
INSERT INTO `migrations` VALUES (31,'2021_02_09_211504_add_type_customer_to_customers',13);
INSERT INTO `migrations` VALUES (32,'2021_02_10_194807_add_info_to_orders',13);
INSERT INTO `migrations` VALUES (33,'2021_02_10_212006_add_payment_method_to_orders',13);
INSERT INTO `migrations` VALUES (34,'2021_07_02_132013_add_weigth_to_products_table',14);
INSERT INTO `migrations` VALUES (35,'2021_04_12_150533_update_table_users',15);
INSERT INTO `migrations` VALUES (36,'2021_04_13_161504_update_table_orders',15);
INSERT INTO `migrations` VALUES (37,'2021_08_07_170433_add_weigth_to_orders_details',15);
INSERT INTO `migrations` VALUES (38,'2021_08_09_211905_add_nullable_fullname_customers',16);
INSERT INTO `migrations` VALUES (39,'2021_10_19_161757_change_name_roles',17);
INSERT INTO `migrations` VALUES (40,'2022_05_11_115456_add_notes_to_stocks_table',18);
INSERT INTO `migrations` VALUES (41,'2022_10_08_181843_change_bulto_type_number_table_products',19);
INSERT INTO `migrations` VALUES (42,'2022_10_08_201339_add_time_to_customers_table',19);
INSERT INTO `migrations` VALUES (43,'2024_05_05_000000_add_key_to_roles_table',20);
INSERT INTO `migrations` VALUES (44,'2024_12_19_000000_correct_users_table_structure',20);
INSERT INTO `migrations` VALUES (45,'2025_08_23_105706_create_promotions_table',20);
INSERT INTO `migrations` VALUES (46,'2025_08_23_105710_create_promotion_products_table',20);
INSERT INTO `migrations` VALUES (47,'2025_08_23_150046_add_promotion_id_to_order_details_table',20);
INSERT INTO `migrations` VALUES (48,'2025_08_23_160000_add_promotion_snapshot_to_order_details_table',21);
INSERT INTO `migrations` VALUES (49,'2026_02_07_100000_create_deliveries_table',22);
INSERT INTO `migrations` VALUES (50,'2026_02_07_100001_create_delivery_orders_table',22);
INSERT INTO `migrations` VALUES (51,'2026_02_07_100002_add_status_to_orders_table',22);
INSERT INTO `migrations` VALUES (52,'2026_02_21_000000_change_discount_to_decimal_in_orders_and_order_details',23);
INSERT INTO `migrations` VALUES (53,'2026_02_23_100003_create_delivery_order_payments_table',24);
INSERT INTO `migrations` VALUES (54,'2026_02_23_100004_migrate_delivery_orders_payments_data',24);
INSERT INTO `migrations` VALUES (55,'2026_02_28_100000_create_account_entries_table',25);
INSERT INTO `migrations` VALUES (56,'2026_02_28_100001_create_account_entry_payment_methods_table',25);
INSERT INTO `migrations` VALUES (57,'2026_02_28_100002_add_current_balance_to_customers_table',25);
INSERT INTO `migrations` VALUES (58,'2026_06_10_100000_backfill_missing_charges_delivery_129',26);
INSERT INTO `migrations` VALUES (59,'2026_09_27_100000_add_source_index_to_account_entries_table',27);
INSERT INTO `migrations` VALUES (60,'2026_10_04_100000_add_performance_indexes_to_orders_and_account_entries',28);
INSERT INTO `migrations` VALUES (61,'2026_10_17_100000_add_idempotency_key_to_account_entries_table',29);
INSERT INTO `migrations` VALUES (62,'2026_10_18_100000_convert_customers_type_to_explicit_values',30);
INSERT INTO `migrations` VALUES (63,'2026_11_07_100000_add_birthday_to_customers_table',30);
INSERT INTO `migrations` VALUES (64,'2026_11_28_100000_widen_orders_total_bruto_and_delivery_cost',31);
INSERT INTO `migrations` VALUES (65,'2026_11_28_100001_backfill_orders_total_bruto',31);
INSERT INTO `migrations` VALUES (66,'2026_12_01_100000_create_product_prices_table',32);
INSERT INTO `migrations` VALUES (67,'2026_12_01_100001_add_update_base_price_to_stock_details_table',32);
INSERT INTO `migrations` VALUES (68,'2026_12_01_100002_drop_tr_update_purchase_price_af_stock_trigger',32);
INSERT INTO `migrations` VALUES (69,'2026_12_01_100003_backfill_product_prices',32);
INSERT INTO `migrations` VALUES (70,'2026_12_06_100000_add_cost_unit_to_order_details_table',32);
INSERT INTO `migrations` VALUES (71,'2026_12_06_100001_backfill_order_details_cost_unit',32);
INSERT INTO `migrations` VALUES (72,'2026_12_09_100000_close_delivery_3_status_only',33);
INSERT INTO `migrations` VALUES (73,'2026_12_11_100000_create_expenses_table',33);
INSERT INTO `migrations` VALUES (76,'2026_12_11_100001_migrate_delivery_expenses_amount_to_expenses',34);
