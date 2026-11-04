# Guia Passo a Passo: Deploy do Prime ERP na AWS EC2 (Free Tier - 12 Meses Grátis)

Este guia cobre desde a criação da máquina na AWS até o sistema estar 100% online e acessível no navegador.

---

## 1. Criar a Instância na AWS

1. Acesse o **Console da AWS** e pesquise por **EC2**.
2. No canto superior direito, escolha a região:
   * **São Paulo (sa-east-1)** para menor tempo de resposta (ping de ~20ms); ou
   * **N. Virgínia (us-east-1)** para a maior compatibilidade do Free Tier.
3. Clique no botão laranja **Executar Instância** (*Launch Instance*):
   * **Nome:** `prime-erp-server`
   * **Sistema Operacional (AMI):** Selecione **Ubuntu** -> **Ubuntu Server 24.04 LTS** (verifique a etiqueta *"Qualificado para o nível gratuito"*).
   * **Tipo de Instância:** Selecione **t2.micro** (1 vCPU, 1 GB de RAM - Free tier eligible).
   * **Par de chaves (Key Pair):**
     * Clique em *Criar novo par de chaves*.
     * Nome: `prime-key`
     * Tipo: `RSA`, formato `.pem`.
     * Baixe o arquivo e guarde com segurança no seu computador.
   * **Configurações de rede (Firewall / Security Group):**
     * Marque:
       * [x] **Permitir tráfego SSH** (porta 22)
       * [x] **Permitir tráfego HTTP da Internet** (porta 80)
       * [x] **Permitir tráfego HTTPS da Internet** (porta 443)
   * **Configurar Armazenamento:**
     * Altere de 8 GB para **25 GB** ou **30 GB** (o Free Tier dá até 30 GB grátis de SSD gp3).
4. Clique em **Executar Instância**. Em 1 minuto o servidor estará rodando.

---

## 2. Conectar na Instância via SSH

No seu terminal Linux/WSL/Mac (ou Git Bash no Windows):

```bash
# Dar permissão correta na chave pem baixada
chmod 400 prime-key.pem

# Conectar na máquina (substitua pelo IP público que a AWS gerou para sua instância)
ssh -i prime-key.pem ubuntu@SEU_IP_PUBLICO_AWS
```

---

## 3. Configurar Memória Virtual (SWAP) - OBRIGATÓRIO

Como a máquina `t2.micro` possui 1 GB de RAM física, criar 3 GB de Swap evita que processos como MySQL e Composer fiquem sem memória.

```bash
sudo fallocate -l 3G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

---

## 4. Instalar Pacotes do Servidor (Nginx, PHP 8.3, MySQL, Node.js)

```bash
# Atualizar repositórios
sudo apt update && sudo apt upgrade -y

# Instalar Nginx, Git, Unzip e utilitários
sudo apt install -y nginx git unzip curl

# Instalar MySQL Server
sudo apt install -y mysql-server

# Instalar PHP 8.3 e extensões do Laravel
sudo apt install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-curl php8.3-gd \
                    php8.3-mbstring php8.3-xml php8.3-zip php8.3-bcmath php8.3-intl \
                    php8.3-sqlite3

# Instalar Composer
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
sudo php composer-setup.php --install-dir=/usr/local/bin --filename=composer
rm composer-setup.php

# Instalar Node.js 22 LTS
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs
```

---

## 5. Configurar o MySQL para o Multi-Tenancy

O Prime ERP precisa de permissão de `CREATE DATABASE` para criar o banco de dados de cada oficina.

```bash
sudo mysql
```

Dentro do prompt do MySQL, execute:

```sql
CREATE DATABASE prime_master CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Criar usuário com permissões completas para criar os bancos dos tenants
CREATE USER 'prime_user'@'localhost' IDENTIFIED BY 'DefinaUmaSenhaForte123!';
GRANT ALL PRIVILEGES ON *.* TO 'prime_user'@'localhost' WITH GRANT OPTION;
FLUSH PRIVILEGES;
EXIT;
```

---

## 6. Clonar o Projeto e Fazer o Build

```bash
# Clonar para /var/www/prime (ajuste com seu repositório Git)
sudo mkdir -p /var/www/prime
sudo chown -R ubuntu:ubuntu /var/www/prime

git clone <URL_DO_SEU_REPOSITORIO_GITHUB> /var/www/prime
cd /var/www/prime

# Instalar dependências PHP de produção
composer install --no-dev --optimize-autoloader

# Configurar o arquivo .env
cp .env.production.example .env
nano .env
# -> Configure DB_PASSWORD, APP_URL com seu IP público, e salve (Ctrl+O, Enter, Ctrl+X)

# Gerar APP_KEY
php artisan key:generate --force

# Rodar migrações do banco MASTER
php artisan migrate --path=database/migrations/master --force

# Link de storage público
php artisan storage:link

# Otimizar rotas e configs
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Build do Frontend Vue 3
cd /var/www/prime/frontend
cp .env.production.example .env
npm install
npm run build
cd /var/www/prime
```

---

## 7. Configurar Nginx e Permissões de Arquivos

```bash
# Ajustar permissões para o servidor web (www-data)
sudo chown -R www-data:www-data /var/www/prime/storage /var/www/prime/bootstrap/cache
sudo chmod -R 775 /var/www/prime/storage /var/www/prime/bootstrap/cache

# Copiar a configuração do Nginx do projeto
sudo cp /var/www/prime/docs/nginx-prime.conf /etc/nginx/sites-available/prime
sudo rm -f /etc/nginx/sites-enabled/default
sudo ln -s /etc/nginx/sites-available/prime /etc/nginx/sites-enabled/

# Testar e reiniciar o Nginx
sudo nginx -t
sudo systemctl restart nginx
sudo systemctl restart php8.3-fpm
```

---

## 8. Pronto! Como Acessar

Abra o navegador e acesse:
```
http://SEU_IP_PUBLICO_AWS
```
O frontend Vue 3 abrirá imediatamente na tela de login, comunicando com a API `/api` do Laravel sem nenhum erro de CORS.
