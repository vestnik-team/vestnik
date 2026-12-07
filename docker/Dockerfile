FROM composer:2 AS composer

FROM pkpofficial/ojs:3_5_0-5
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
