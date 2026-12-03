#!/bin/bash

echo "========================================="
echo " Inizio Setup Mymoode Client (moOde-nopi)"
echo "========================================="

# 1. Configurazione cartelle e permessi
echo "[1/4] Impostazione permessi e cartella cache..."
sudo mkdir -p cache
sudo chown -R www-data:www-data cache
sudo chmod -R 0775 cache

# Cambia il proprietario dell'intera directory di lavoro
sudo chown -R www-data:www-data .
sudo chmod -R 0775 .

# 2. Configurazione log per script ausiliari Python
echo "[2/4] Creazione file di log per lo script Python..."
sudo touch /var/log/moode_radiocover_plus.log
sudo chmod 666 /var/log/moode_radiocover_plus.log

# 3. Scaricamento asset offline (Bootstrap Icons)
echo "[3/4] Scaricamento icone per funzionamento offline..."
sudo mkdir -p bootstrap-icons/fonts

# Scarica il CSS e il Font vettoriale in modalità silenziosa
sudo wget -q -O bootstrap-icons/bootstrap-icons.css "https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"
sudo wget -q -O bootstrap-icons/fonts/bootstrap-icons.woff2 "https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/fonts/bootstrap-icons.woff2"

# Corregge i percorsi nel file CSS per farli puntare alla cartella locale
sudo sed -i 's/\.\/fonts\//fonts\//g' bootstrap-icons/bootstrap-icons.css

# Assegna i permessi corretti alla struttura icone
sudo chown -R www-data:www-data bootstrap-icons
sudo chmod -R 0775 bootstrap-icons

# 4. Adattamento specifico per moOde-nopi (Debian Trixie x86_64 / Armbian)
echo "[4/4] Configurazione permessi sudoers e patch anti-blocco per noPi..."

cat << 'EOF' | sudo tee /etc/sudoers.d/mymoode > /dev/null
www-data ALL=(ALL) NOPASSWD: /usr/bin/bluetoothctl, /usr/bin/systemctl start camilladsp, /usr/bin/systemctl stop camilladsp, /usr/bin/systemctl is-active camilladsp
EOF
sudo chmod 0440 /etc/sudoers.d/mymoode

if [ -f "mpd_bridge.php" ]; then
    sudo sed -i "s/sudo bluetoothctl/timeout 0.5 sudo -n bluetoothctl/g" mpd_bridge.php
    sudo sed -i "s/sudo systemctl/sudo -n systemctl/g" mpd_bridge.php
    sudo chown www-data:www-data mpd_bridge.php
fi

echo "========================================="
echo " Setup moOde-nopi Completato!"
echo " L'interfaccia è pronta all'indirizzo /vumeter"
echo "========================================="
