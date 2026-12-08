<?php
// ============================================================
// Configuración LOCAL (XAMPP / desarrollo). Copia este archivo como config.local.php y rellénalo.
// config.local.php está en .gitignore y .dockerignore: NUNCA se sube al repositorio ni a Azure.
// En Azure estos valores se ponen como variables de entorno ("Application settings"), no aquí.
// ============================================================

const DB_HOST = 'localhost';
const DB_NAME = 'mesa_ayuda';
const DB_USER = 'mesa_user';
const DB_PASS = 'cambia-esta-clave';

// Claves de Gemini en ORDEN DE PRIORIDAD (https://aistudio.google.com/app/apikey)
const GEMINI_API_KEYS = [
    'PEGA_AQUI_TU_CLAVE_1',
    // 'PEGA_AQUI_TU_CLAVE_2',
];

// Contraseñas del login (modo 'clave'). En desarrollo, si omites CLAVE_ANALISTA todos entran como analista.
// const CLAVE_USUARIO  = 'una-clave-para-usuarios';
// const CLAVE_ANALISTA = 'otra-clave-distinta-para-analistas';

// Ejemplos de otros ajustes (todos opcionales; la lista completa está en config.php):
// const SEDES_VALIDAS      = ['Lima', 'Lambayeque', 'Chiclayo', 'Piura'];
// const CORREO_DOMINIOS    = ['empresa.com'];
// const CONFIRMAR_ANTES_DE_CREAR = true;
