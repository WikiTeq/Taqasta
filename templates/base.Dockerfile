ENV MW_VERSION=REL1_43 \
	MW_CORE_VERSION=1.43.15 \
	WWW_ROOT=/var/www/mediawiki \
	MW_HOME=/var/www/mediawiki/w \
	MW_LOG=/var/log/mediawiki \
	MW_ORIGIN_FILES=/mw_origin_files \
	MW_VOLUME=/mediawiki \
	MW_IMPORT_VOLUME=/import \
	WWW_USER=www-data \
	WWW_GROUP=www-data \
	APACHE_LOG_DIR=/var/log/apache2 \
	GIT_HTTP_USER_AGENT="WikiTeq-Taqasta/1.0 (https://wikiteq.com)"

# ImageMagick policy installer, run in the system setup below
COPY _sources/scripts/imagemagick-policy.py /tmp/imagemagick-policy.py

# System setup
RUN set x; \
  rm -rf /var/lib/apt/lists/* && \
  apt-get clean && \
  apt-get update && \
  apt-get install -y --no-install-recommends \
    wget \
    lsb-release \
    apt-transport-https \
    ca-certificates && \
  wget -q -O /etc/apt/trusted.gpg.d/php.gpg https://packages.sury.org/php/apt.gpg && \
  echo "deb https://packages.sury.org/php/ $(lsb_release -sc) main" | tee /etc/apt/sources.list.d/php.list && \
  apt-get update && \
  apt-get install -y --no-install-recommends \
	git \
	inotify-tools \
	gpg \
	imagemagick \
	librsvg2-bin \
	python3-pygments \
	msmtp \
	msmtp-mta \
	patch \
	vim \
	mc \
	nano \
	curl \
	iputils-ping \
	unzip \
	gnupg \
	default-mysql-client \
	rsync \
	lynx \
	poppler-utils \
	ghostscript \
	gettext-base \
	php-pear \
	liblua5.1-0 \
	liblua5.1-0-dev \
	monit \
	zip \
	weasyprint \
	pandoc \
	clamav \
	exiv2 \
	libimage-exiftool-perl \
	ploticus \
	djvulibre-bin \
	fonts-hosny-amiri \
	jq \
	tzdata-legacy \
  build-essential \
  pkg-config && \
  apt-get satisfy -y --no-install-recommends \
	'apache2 (>= 2.4.72-1~deb12u1)' \
	'ffmpeg (>= 7:7.1.6-0+deb13u1)' \
	'php8.3 (>= 8.3.38)' \
	'php8.3-mysql (>= 8.3.38)' \
	'php8.3-cli (>= 8.3.38)' \
	'php8.3-gd (>= 8.3.38)' \
	'php8.3-mbstring (>= 8.3.38)' \
	'php8.3-xml (>= 8.3.38)' \
	'php8.3-intl (>= 8.3.38)' \
	'php8.3-opcache (>= 8.3.38)' \
	php8.3-apcu \
	php8.3-redis \
	'php8.3-curl (>= 8.3.38)' \
	'php8.3-ldap (>= 8.3.38)' \
	'php8.3-tidy (>= 8.3.38)' \
	'php8.3-zip (>= 8.3.38)' \
	php8.3-xhprof \
	'php8.3-dev (>= 8.3.38)' && \
	# LuaSandbox 4.2.1 is not on PECL yet and upstream dropped package.xml,
	# so build the fixed upstream tag from source.
	wget -q -O /tmp/luasandbox.tgz https://github.com/wikimedia/php-luasandbox/archive/refs/tags/4.2.1.tar.gz && \
	mkdir -p /tmp/luasandbox && \
	tar -xzf /tmp/luasandbox.tgz -C /tmp/luasandbox --strip-components=1 && \
	cd /tmp/luasandbox && \
	phpize8.3 && \
	./configure --with-php-config=php-config8.3 && \
	make -j"$(nproc)" && \
	make install && \
	cd / && \
	rm -rf /tmp/luasandbox /tmp/luasandbox.tgz && \
	pecl -d php_suffix=8.3 install excimer && \
	# Deny the Ghostscript-backed ImageMagick formats (PS/PDF/EPS/XPS
	# family, aliases included). The installer parses the packaged
	# policy XML, appends the deny rules, and verifies the effective
	# policy, so a packaged-policy change fails the build loudly.
	python3 /tmp/imagemagick-policy.py && \
	rm /tmp/imagemagick-policy.py

RUN set x; \
	apt-get -y remove php-pear php8.3-dev liblua5.1-0-dev && \
  apt-get clean && \
	rm -rf /var/lib/apt/lists/*

# FORCE USING PHP 8.3 (same for phar)
# For some reason sury provides other versions, see
# https://github.com/oerdnj/deb.sury.org/wiki/Frequently-Asked-Questions
RUN set -x; \
	update-alternatives --set php /usr/bin/php8.3 && \
	update-alternatives --set phar /usr/bin/phar8.3 && \
	update-alternatives --set phar.phar /usr/bin/phar.phar8.3

# Post install configuration
RUN set -x; \
	# Remove default config
	rm /etc/apache2/sites-enabled/000-default.conf && \
	rm /etc/apache2/sites-available/000-default.conf && \
	rm -rf /var/www/html && \
	# Enable rewrite module
	a2enmod rewrite && \
	# Create directories
	mkdir -p $MW_HOME && \
	mkdir -p $MW_LOG && \
	mkdir -p $MW_ORIGIN_FILES && \
	mkdir -p $MW_VOLUME

# Composer
RUN set -x; \
	curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer && \
	composer self-update 2.11.3
