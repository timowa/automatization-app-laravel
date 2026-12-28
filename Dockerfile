FROM php:8.4-fpm

LABEL maintainer="vk19-app"

# Системные зависимости
RUN apt-get update && apt-get install -y \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    zip \
    unzip \
    libfreetype6-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libicu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath zip intl \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Лимиты загрузки файлов (визитки и др.)
COPY docker/php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini

# Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Node.js + npm (для Vite/Tailwind)
RUN curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get install -y nodejs \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

# Подготовка директорий для VK-логов
RUN mkdir -p /var/www/html/storage/logs/vk/posts \
    /var/www/html/storage/logs/vk/reposts \
    /var/www/html/storage/logs/vk/sync \
    /var/www/html/storage/logs/vk/tokens \
    /var/www/html/storage/logs/vk/stats

# Entrypoint для исправления прав при старте контейнера
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Install hl log viewer
ARG TARGETARCH
RUN case "$TARGETARCH" in \
        amd64) hl_arch=x86_64 ;; \
        arm64) hl_arch=arm64 ;; \
        *) echo "Unsupported hl architecture: $TARGETARCH" >&2; exit 1 ;; \
    esac \
    && apt-get update \
    && apt-get install -y --no-install-recommends curl less ca-certificates \
    && curl -fsSL "https://github.com/pamburus/hl/releases/latest/download/hl-linux-${hl_arch}-musl.tar.gz" \
        -o /tmp/hl.tar.gz \
    && tar -xzf /tmp/hl.tar.gz -C /usr/local/bin hl \
    && chmod +x /usr/local/bin/hl \
    && rm -rf /tmp/hl.tar.gz /var/lib/apt/lists/*

ENV LESS="-R --mouse"

EXPOSE 9000

CMD ["/usr/local/bin/entrypoint.sh"]
