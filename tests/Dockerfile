ARG PHP=8.3
FROM wordpress:cli-php${PHP}

USER root
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ARG WORDPRESS=7.2
ARG WOOCOMMERCE=11.4.1
RUN php -d memory_limit=512M /usr/local/bin/wp core download --version=${WORDPRESS} --path=/wordpress --allow-root \
    && curl -fsSL -o /tmp/woocommerce.zip https://downloads.wordpress.org/plugin/woocommerce.${WOOCOMMERCE}.zip \
    && unzip -q /tmp/woocommerce.zip -d /wordpress/wp-content/plugins \
    && rm /tmp/woocommerce.zip

# WordPress' own test library, of the same version
WORKDIR /tools
RUN composer init --quiet --name=dropday/tests \
    && composer require --quiet --no-interaction phpunit/phpunit:^9.6 yoast/phpunit-polyfills:^2.0 "wp-phpunit/wp-phpunit:~${WORDPRESS}.0"

ENV PATH="/tools/vendor/bin:${PATH}" WP_PHPUNIT__TESTS_CONFIG=/wordpress/wp-content/plugins/dropday/tests/wp-tests-config.php
WORKDIR /wordpress/wp-content/plugins/dropday
ENTRYPOINT ["phpunit", "-c", "tests/phpunit.xml"]
