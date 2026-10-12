# Backend Performance Report (Local & Aiven Cloud)

## 1. Test Setup
*   **Testing Method:** Emulated application bootstrap load testing (sequential requests avoiding single-threaded `artisan serve` overhead on Windows).
*   **Environment:** 
    *   OS: Windows 11
    *   PHP: 8.3 (Local)
    *   Database: Aiven Cloud (MySQL/PostgreSQL)
    *   Application: Laravel 11 with Stancl Tenancy
*   **Target Domain (Tenant):** `loishop`

## 2. Load Test Results

### 2.1 Endpoint: `GET /api/shop-info`
*This is a lightweight endpoint querying tenant information.*

*   **Total Requests:** 100
*   **Successful:** 100
*   **Duration:** 49.92 seconds
*   **Requests per Second (RPS):** 2.0
*   **Average Response Time:** 498.93 ms
*   **P95 Response Time:** 559.33 ms
*   **Max Response Time:** 2205.30 ms

### 2.2 Endpoint: `GET /api/products`
*This is a heavier endpoint querying catalog data from the tenant database on Aiven Cloud.*

#### Before Optimization
*   **Total Requests:** 50
*   **Successful:** 50
*   **Duration:** 98.65 seconds
*   **Requests per Second (RPS):** 0.51
*   **Average Response Time:** 1972.69 ms
*   **P95 Response Time:** 2071.00 ms
*   **Max Response Time:** 4290.18 ms

#### After Optimization
*   **Total Requests:** 50
*   **Successful:** 50
*   **Duration:** 94.35 seconds
*   **Requests per Second (RPS):** 0.53
*   **Average Response Time:** 1886.66 ms
*   **P95 Response Time:** 1900.87 ms
*   **Max Response Time:** 4033.48 ms

## 3. Performance Analysis & DB Evaluation

### 3.1 Aiven Cloud Database Capability
The bottleneck observed is primarily driven by the latency of connecting to a remote Aiven Cloud database from a local Windows environment.
*   **Latency Overhead:** Each request requires resolving connection overhead over the public internet to Aiven Cloud. This explains why lightweight endpoints like `/api/shop-info` still take ~500ms on average, and heavier queries like `/api/products` take ~1900ms.
*   **Database Load:** Aiven Cloud successfully handled all connection requests without dropping any (100% success rate), indicating that the DB instance itself can handle the load, but network latency is the limiting factor.

### 3.2 Local PHP/Laravel Bottlenecks
*   Windows local development limits the ability to use concurrent non-blocking load testing tools accurately against `php artisan serve` due to its single-threaded nature.
*   PHP-FPM/Nginx or Laravel Octane (Swoole/FrankenPHP) should be used in production to resolve process-blocking issues.
*   The application processes heavy ORM logic sequentially per request during local test simulation, dropping the RPS drastically compared to what a Linux-based production server would yield.

## 4. Recommendations for Production
1.  **Production Environment:** Use a dedicated Linux server with Nginx + PHP-FPM or Laravel Octane to achieve high concurrency.
2.  **Database Placement:** Ensure Nginx/PHP and Aiven Cloud DB are in the same cloud region/VPC to drop network latency from ~500ms to <10ms.
3.  **Caching:** Implement Redis (or similar) caching for `shop-info` and `products` to prevent hitting the Aiven DB for read-heavy operations.
