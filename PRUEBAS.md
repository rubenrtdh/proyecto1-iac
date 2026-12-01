# Informe de pruebas

Comprobaciones de las tres modificaciones del hosting. Se hacen con el escenario ya
levantado desde un clon nuevo (`tofu apply` y `ansible-playbook site.yaml`), con
`/etc/hosts` apuntando los dominios a la IP NAT de `web` y con `ansible/.vault_pass`
en su sitio, igual que en la parte común de la prueba.

Todas las órdenes se lanzan **en mi equipo, en el directorio `ansible/`** del
repositorio. Las que se ejecutan en una máquina del escenario se lanzan con Ansible
(`ansible <máquina> ...`), así no hace falta saber sus IP. Cada comprobación limpia lo
que crea, así que se pueden repetir.

## Modificación 1: hosting multicliente gestionado desde una lista

Qué demuestra: cada cliente de `clientes.yaml` tiene su web con su aplicación, y su
propia base de datos con un usuario que no puede entrar en la de otro cliente.

### 1.1. Cada cliente de la lista tiene su web con su aplicación

* Dónde: en mi equipo, en el directorio `ansible/`
* Orden:

  ```
  curl -s http://hosting.ruben.org | grep -oP '<a href="http://\K[^"]+'
  curl -s http://www.ruben.org | grep -o "<title>.*</title>"
  curl -sL http://blog.ruben.org | grep -m1 -o "WordPress"
  ```

* Resultado esperado:
  * La página del hosting lista los dos clientes de alta: `www.ruben.org` y `blog.ruben.org`.
  * `www.ruben.org` sirve el guestbook: `<title>Guestbook en PHP + MariaDB</title>`.
  * `blog.ruben.org` sirve WordPress: `WordPress`.

### 1.2. El usuario de un cliente no puede entrar en la base de datos de otro

* Dónde: en mi equipo, en el directorio `ansible/` (la orden se ejecuta en la máquina
  `php`, que es desde donde se conectan las aplicaciones; Ansible saca la contraseña
  de `libro` del vault, no se escribe en ningún sitio)
* Orden:

  ```
  ansible php -a "mysql -h {{ ip_datos_bd }} -u libro_user -p{{ vault_secretos.libro.db_password }} blog -e 'SELECT DATABASE()'"
  ansible php -a "mysql -h {{ ip_datos_bd }} -u libro_user -p{{ vault_secretos.libro.db_password }} libro -e 'SELECT DATABASE()'"
  ```

* Resultado esperado:
  * Primera orden (base de datos de `blog`): `php | FAILED | rc=1 >>` y la línea
    `ERROR 1044 (42000): Access denied for user 'libro_user'@'10.0.0.40' to database 'blog'`.
  * Segunda orden (su propia base de datos): `php | CHANGED | rc=0 >>` y debajo
    `DATABASE()` y `libro`.

## Modificación 2: NAS con un espacio por cliente

Qué demuestra: los ficheros de cada cliente están en el NAS y la web los sirve desde
ahí, con el mismo usuario en todas las máquinas; y cada cliente solo puede entrar en
su propio espacio.

### 2.1. Lo que se guarda en el espacio del cliente en el NAS lo sirve la web

* Dónde: en mi equipo, en el directorio `ansible/` (se escribe un fichero en el NAS,
  se pide a la web desde mi equipo, se mira en `web` con el usuario de Apache y se
  borra)
* Orden:

  ```
  ansible nas -b -m shell -a "echo 'hola desde el NAS' > /srv/nfs/clientes/libro/nas.txt && chown libro:www-data /srv/nfs/clientes/libro/nas.txt"
  curl -s http://www.ruben.org/nas.txt
  ansible web -b -m shell -a "sudo -u www-data ls -l /var/www/clientes/libro/nas.txt"
  ansible nas -b -a "rm /srv/nfs/clientes/libro/nas.txt"
  ```

* Resultado esperado:
  * El `curl` devuelve `hola desde el NAS`: el fichero solo se ha creado en el NAS y la
    web lo sirve sin copiarlo.
  * En `web`, Apache (`www-data`) ve el fichero con el mismo dueño que en el NAS:
    `-rw-r--r-- 1 libro www-data 18 ... /var/www/clientes/libro/nas.txt`.

### 2.2. Cada cliente solo puede entrar en su propio espacio

* Dónde: en mi equipo, en el directorio `ansible/` (la orden se ejecuta en `nas`)
* Orden:

  ```
  ansible nas -b -m shell -a "sudo -u blog ls /srv/nfs/clientes/libro 2>&1; echo ---; sudo -u libro ls /srv/nfs/clientes/libro"
  ```

* Resultado esperado:
  * Con el usuario `blog`:
    `ls: cannot open directory '/srv/nfs/clientes/libro': Permission denied`.
  * Después de `---`, con el usuario `libro` (el dueño), la lista de los ficheros del
    guestbook, entre ellos `config.php` e `index.php`.

## Modificación 3: PHP-FPM, un PHP aislado por cliente

Qué demuestra: el PHP de cada cliente se ejecuta en la máquina `php`, en su propio pool
con su usuario, y no en `web`; y un cliente malicioso no puede leer los datos de otro
ni del sistema, ni ejecutar comandos, y tiene los límites de su plan.

### 3.1. Un pool por cliente en `php` y ningún PHP en `web`

* Dónde: en mi equipo, en el directorio `ansible/`
* Orden:

  ```
  ansible php -a "ps -C php-fpm8.4 -o user:8,cmd"
  ansible web -m shell -a "command -v php || echo 'sin PHP'; grep -h SetHandler /etc/apache2/sites-enabled/*.conf"
  ```

* Resultado esperado:
  * En `php`: `root     php-fpm: master process (/etc/php/8.4/fpm/php-fpm.conf)` y
    debajo líneas `libro    php-fpm: pool libro` y `blog     php-fpm: pool blog`.
    Ninguna línea de `www-data`.
  * En `web`: `sin PHP` y las dos líneas
    `SetHandler "proxy:fcgi://10.0.0.40:9002"` (blog) y
    `SetHandler "proxy:fcgi://10.0.0.40:9001"` (libro).

### 3.2. Un cliente malicioso no llega a los datos de otro y tiene los límites de su plan

Se usa el script `pruebas/aislamiento.php` del repositorio: intenta leer la
configuración de los dos clientes y `/etc/passwd`, ejecutar comandos y reservar 200 MB
de memoria. Se sube al espacio de `libro` (plan básico) y al de `blog` (plan premium)
con el dueño de cada uno, se abre desde mi equipo y se borra.

* Dónde: en mi equipo, en el directorio `ansible/`
* Orden:

  ```
  ansible nas -b -m copy -a "src=../pruebas/aislamiento.php dest=/srv/nfs/clientes/libro/aislamiento.php owner=libro group=www-data"
  ansible nas -b -m copy -a "src=../pruebas/aislamiento.php dest=/srv/nfs/clientes/blog/aislamiento.php owner=blog group=www-data"
  curl -s http://www.ruben.org/aislamiento.php
  curl -s http://blog.ruben.org/aislamiento.php
  ansible nas -b -m shell -a "rm /srv/nfs/clientes/*/aislamiento.php"
  ```

* Resultado esperado:
  * `libro` (plan básico):
    * `Máquina que ejecuta PHP: php` y `Usuario que ejecuta PHP: libro`
    * `memory_limit: 128M`
    * `Leer config.php del cliente libro: leído`
    * `Leer wp-config.php del cliente blog: DENEGADO`
    * `Leer /etc/passwd de la máquina php: DENEGADO`
    * `Ejecutar comandos (shell_exec): DESACTIVADO`
    * `Reservar 200 MB de memoria: LÍMITE DEL PLAN: Allowed memory size of 134217728 bytes exhausted (tried to allocate 209719296 bytes)`
  * `blog` (plan premium):
    * `Máquina que ejecuta PHP: php` y `Usuario que ejecuta PHP: blog`
    * `memory_limit: 256M`
    * `Leer config.php del cliente libro: DENEGADO`
    * `Leer wp-config.php del cliente blog: leído`
    * `Leer /etc/passwd de la máquina php: DENEGADO`
    * `Ejecutar comandos (shell_exec): DESACTIVADO`
    * `Reservar 200 MB de memoria: conseguido`
