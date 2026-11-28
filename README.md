# Proyecto 1: Infraestructura como código — Hosting Rubén

Escenario creado con **OpenTofu** (libvirt/KVM) y configurado con **Ansible** que
funciona como un pequeño **proveedor de hosting**: cada cliente tiene su web, su base
de datos, su espacio en el NAS y su propio PHP aislado con los límites de su plan, y se
dan de alta y de baja editando una lista.

Aplicaciones que ofrece el hosting:

- [guestbook_php](https://github.com/josedom24/guestbook_php): libro de visitas en PHP con MariaDB.
- [WordPress](https://es.wordpress.org/).

## Escenario

```
                                 Equipo anfitrión
                                        │
     ┌─────────────── red p1-nat (NAT + DHCP) 192.168.120.0/24 ───────────────┐
     │                     │                      │                      │
web (Debian 13)     php (Debian 13)        bd (Ubuntu 26.04)       nas (Debian 13)
Apache (sin PHP)    PHP-FPM: un pool       MariaDB: una BD y un    NFS: un espacio
un vhost por        por cliente, con su    usuario por cliente     por cliente
cliente             usuario y su plan      (solo desde php)
monta los espacios  monta los espacios
en solo lectura     en lectura/escritura
ens4: 10.0.0.10     ens4: 10.0.0.40        ens4: 10.0.0.20         ens4: 10.0.0.30
     │                     │                      │                      │
     └─────────────── red p1-datos (muy aislada) 10.0.0.0/24 ──────────────────┘
```

Camino de una visita a `blog.ruben.org/index.php`:

```
navegador ──► web (Apache) ──proxy_fcgi──► php:9002 (pool "blog", usuario blog)
                                               ├──► nas  (ficheros del cliente, NFS)
                                               └──► bd   (base de datos blog)
```

- **p1-nat**: acceso desde el anfitrión y salida a internet.
- **p1-datos**: red muy aislada con IP estáticas por la que se comunican las máquinas.
- **web**: Apache sirve los ficheros estáticos y pasa los `.php` al pool del cliente
  en la máquina php. No tiene PHP instalado ni puede leer las contraseñas de los clientes.
- **php**: un pool PHP-FPM por cliente. Cada pool trabaja con el usuario del cliente,
  escucha en su puerto (7000 + uid) solo para web y tiene los límites de su plan.
- **bd**: MariaDB solo escucha en la red de datos, y el usuario de cada cliente solo
  tiene permisos sobre su base de datos y solo se puede conectar desde php.
- **nas**: guarda los ficheros de los clientes. Cada espacio se exporta por NFS solo a
  web (solo lectura) y a php (lectura y escritura).

## Requisitos

- KVM/libvirt y OpenTofu instalados.
- Imágenes base en el pool `default`: `debian13-base.qcow2` (web, nas y php) y `ubuntu2604-base.qcow2` (bd).
- Unos 4 GB de RAM libres (cuatro máquinas de 1 GB; se cambia en `opentofu/variables.tf`).
- Una clave SSH en `~/.ssh/id_ed25519.pub` (se cambia en `opentofu/variables.tf`).
- Ansible con las colecciones `community.mysql` y `ansible.posix`:

  ```bash
  ansible-galaxy collection install -r ansible/requirements.yml
  ```

- La contraseña de Ansible Vault en el fichero `ansible/.vault_pass` (no se sube al
  repositorio):

  ```bash
  echo 'contraseña-del-vault' > ansible/.vault_pass
  chmod 600 ansible/.vault_pass
  ```

## Despliegue

```bash
git clone https://github.com/rubenrtdh/proyecto1-iac.git
cd proyecto1-iac/opentofu
tofu init
tofu apply
cd ../ansible
ansible-playbook site.yaml
```

`tofu apply` crea las redes y las máquinas y genera el inventario `ansible/hosts`
con sus IP. `ansible-playbook site.yaml` comprueba la lista de clientes y configura
las máquinas con estos roles:

| Rol                 | Máquinas      | Qué hace |
|---------------------|---------------|----------|
| `commons`           | todas         | Actualiza el sistema e instala paquetes comunes |
| `bd`                | bd            | MariaDB en la red de datos; base de datos y usuario de cada cliente (solo desde php); tablas del guestbook; baja de clientes |
| `usuarios_clientes` | nas, php, web | Un usuario y un grupo del sistema por cliente, con el mismo UID en todas las máquinas |
| `nas`               | nas           | Servidor NFS; un espacio por cliente (dueño el cliente, grupo `www-data`, `2750`) exportado a web (`ro`) y a php (`rw`); baja de clientes |
| `guestbook`         | nas           | Despliega el guestbook en el espacio del cliente (con su usuario) y genera su `config.php` (`0600`) |
| `wordpress`         | nas           | Despliega WordPress en el espacio del cliente y genera su `wp-config.php` (`0600`) |
| `nfs_cliente`       | php, web      | Monta por NFS el espacio de cada cliente en `/var/www/clientes/<cliente>`; desmonta los de baja |
| `php_fpm`           | php           | PHP-FPM con un pool por cliente: su usuario, su puerto, `open_basedir`, sesiones y temporales privados y los límites de su plan; baja de clientes |
| `web`               | web           | Apache sin PHP (`proxy_fcgi`); virtual host de cada cliente; página por defecto del hosting; baja de clientes |

Al dar de baja a un cliente el orden importa, y por eso `site.yaml` tiene dos jugadas
antes de la del NAS:

1. php borra el pool del cliente y reinicia PHP-FPM (si sus procesos siguieran
   funcionando no se podría borrar su usuario).
2. web y php desmontan su espacio.
3. El NAS borra el espacio, y bd su base de datos y su usuario.

## Clientes del hosting

Los clientes están en `ansible/group_vars/all/clientes.yaml`:

```yaml
clientes:
  - nombre: blog              # base de datos, usuario y directorio
    uid: 2002                 # usuario del sistema (2000-2999), no se reutiliza
    dominio: blog.ruben.org
    aplicacion: wordpress     # guestbook | wordpress
    plan: premium             # basico | premium
    estado: alta              # alta | baja
```

- **Dar de alta un cliente**: añadir su contraseña en el vault y un elemento a la
  lista, y ejecutar `ansible-playbook site.yaml`.

  ```bash
  ansible-vault edit group_vars/all/vault.yaml
  ```

- **Dar de baja un cliente**: cambiar su `estado` a `baja` y ejecutar el playbook. Se
  borran su pool PHP, su virtual host, su espacio en el NAS, su base de datos y sus
  usuarios.

Al empezar, el playbook comprueba la lista (nombres, UID y dominios sin repetir,
aplicación y plan válidos, contraseña en el vault) y los límites de los planes, y se
para si hay algún error.

## Planes

Los planes están en `ansible/group_vars/all/main.yaml` y fijan los límites del pool
PHP-FPM de cada cliente:

| Plan      | Procesos PHP a la vez | Memoria por proceso | Subida máxima |
|-----------|-----------------------|---------------------|---------------|
| `basico`  | 3                     | 128M                | 8M            |
| `premium` | 8                     | 256M                | 64M           |

Para cambiar de plan a un cliente basta con cambiar su `plan` en `clientes.yaml` y
ejecutar el playbook: se regenera su pool y se reinicia PHP-FPM (antes se comprueba la
configuración con `php-fpm --test`, así que un error no deja a nadie sin servicio).

## Aislamiento entre clientes

Cada cliente está separado de los demás en varias capas:

- Su PHP trabaja con **su usuario**: no puede leer los ficheros de otro cliente
  (espacios `2750` y ficheros de configuración `0600`).
- `open_basedir`: PHP solo abre ficheros de su espacio y de su carpeta privada
  (`/var/lib/php-clientes/<cliente>`, donde están sus sesiones y temporales).
- Funciones para ejecutar comandos desactivadas (`exec`, `shell_exec`, `system`...).
- Los límites de su plan (`php_admin_value`: el cliente no los puede cambiar).
- Su usuario de la base de datos solo tiene permisos en su base de datos.

En la carpeta `pruebas/` está `aislamiento.php`, un script que intenta leer los ficheros
de otro cliente y de la máquina, ejecutar comandos y gastar 200 MB de memoria. Se puede
copiar al espacio de un cliente para comprobarlo:

```bash
ssh debian@<IP del nas> 'sudo -u blog tee /srv/nfs/clientes/blog/aislamiento.php' < pruebas/aislamiento.php
curl http://blog.ruben.org/aislamiento.php
ssh debian@<IP del nas> 'sudo rm /srv/nfs/clientes/blog/aislamiento.php'
```

Las contraseñas de los clientes y la semilla de las claves de WordPress están
cifradas en `ansible/group_vars/all/vault.yaml` con **Ansible Vault**.

## Acceso a las webs

Ver la IP de web con `tofu output` y añadir al `/etc/hosts` del equipo:

```
<IP de web>   www.ruben.org blog.ruben.org hosting.ruben.org
```

- http://www.ruben.org: guestbook del cliente `libro`.
- http://blog.ruben.org: WordPress del cliente `blog` (la primera vez se completa su
  instalación desde el navegador).
- http://hosting.ruben.org: página del hosting con los clientes activos. Cualquier
  dominio que no sea de un cliente dado de alta muestra esta página.

## Destruir el escenario

```bash
cd opentofu
tofu destroy
```
