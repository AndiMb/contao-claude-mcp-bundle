# Wegwerf-Contao nur zum Testen. Keine echten Daten.
ARG PHP=8.4
FROM php:${PHP}-apache AS minimal
ARG CONTAO=5.7
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/bin/
RUN install-php-extensions intl gd pdo_mysql zip opcache exif && a2enmod rewrite headers \
 && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/*.conf \
 && printf '<Directory /var/www/html/public>\nAllowOverride All\nRequire all granted\n</Directory>\nSetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1\n' > /etc/apache2/conf-enabled/contao.conf \
 && printf 'memory_limit=1G\n' > /usr/local/etc/php/conf.d/m.ini \
 && apt-get update && apt-get install -y --no-install-recommends git unzip mariadb-client
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1
RUN composer create-project --no-interaction --no-scripts contao/managed-edition:${CONTAO}.* /var/www/html \
 && composer remove --no-interaction --no-scripts -d /var/www/html contao/news-bundle contao/calendar-bundle contao/comments-bundle contao/faq-bundle contao/newsletter-bundle contao/listing-bundle

# Mit den üblichen und einigen fremden Erweiterungen
FROM minimal AS full
ARG CONTAO=5.7
RUN composer require -W --no-interaction --no-scripts -d /var/www/html contao/news-bundle:${CONTAO}.* contao/calendar-bundle:${CONTAO}.* contao/comments-bundle:${CONTAO}.* contao/faq-bundle:${CONTAO}.* contao/newsletter-bundle:${CONTAO}.* contao/listing-bundle:${CONTAO}.* \
  madeyourday/contao-rocksolid-columns madeyourday/contao-rocksolid-custom-elements madeyourday/contao-rocksolid-icon-picker madeyourday/contao-rocksolid-slider terminal42/contao-leads terminal42/notification_center
