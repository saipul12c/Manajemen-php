(function () {
  'use strict';

  const DATABASE_NAME = 'manajemen-offline';
  const DATABASE_VERSION = 1;
  const STORE_NAME = 'attendance-scans';
  let databasePromise;

  function openDatabase() {
    if (!('indexedDB' in window)) {
      return Promise.reject(new Error('IndexedDB tidak tersedia di browser ini.'));
    }
    if (databasePromise) return databasePromise;

    databasePromise = new Promise((resolve, reject) => {
      const request = indexedDB.open(DATABASE_NAME, DATABASE_VERSION);
      request.onupgradeneeded = () => {
        const database = request.result;
        if (!database.objectStoreNames.contains(STORE_NAME)) {
          database.createObjectStore(STORE_NAME, { keyPath: 'requestId' });
        }
      };
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error || new Error('Database offline gagal dibuka.'));
      request.onblocked = () => reject(new Error('Database offline sedang dipakai tab lain.'));
    });
    return databasePromise;
  }

  function transactionDone(transaction) {
    return new Promise((resolve, reject) => {
      transaction.oncomplete = resolve;
      transaction.onerror = () => reject(transaction.error || new Error('Transaksi offline gagal.'));
      transaction.onabort = () => reject(transaction.error || new Error('Transaksi offline dibatalkan.'));
    });
  }

  async function list(userId) {
    const database = await openDatabase();
    const transaction = database.transaction(STORE_NAME, 'readonly');
    const completion = transactionDone(transaction);
    const request = transaction.objectStore(STORE_NAME).getAll();
    const records = await new Promise((resolve, reject) => {
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error || new Error('Antrean presensi gagal dibaca.'));
    });
    await completion;
    return records
      .filter((record) => record.userId === userId)
      .sort((left, right) => left.queuedAt.localeCompare(right.queuedAt));
  }

  async function save(record) {
    const database = await openDatabase();
    const transaction = database.transaction(STORE_NAME, 'readwrite');
    const completion = transactionDone(transaction);
    transaction.objectStore(STORE_NAME).put(record);
    await completion;
  }

  async function remove(requestId) {
    const database = await openDatabase();
    const transaction = database.transaction(STORE_NAME, 'readwrite');
    const completion = transactionDone(transaction);
    transaction.objectStore(STORE_NAME).delete(requestId);
    await completion;
  }

  window.OfflineAttendanceQueue = Object.freeze({ list, save, remove });
})();
