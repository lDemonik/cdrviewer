import { localDate } from '../../public/assets/domain.js';

export const OPERATORS = [
  { name: 'Анна · демо', ext: '101', team: 'Отдел продаж' },
  { name: 'Михаил · демо', ext: '102', team: 'Отдел продаж' },
  { name: 'Елена · демо', ext: '103', team: 'Поддержка' },
  { name: 'Дмитрий · демо', ext: '104', team: 'Поддержка' },
  { name: 'Ольга · демо', ext: '105', team: 'Приёмная' },
];

export function createDemoCalls(now = new Date()) {
  let seed = 71214;
  const random = () => ((seed = (seed * 16807) % 2147483647) - 1) / 2147483646;
  const calls = [];
  for (let day = 0; day < 7; day++) {
    const count = [68, 57, 76, 61, 48, 32, 24][day];
    for (let index = 0; index < count; index++) {
      const date = new Date(now.getFullYear(), now.getMonth(), now.getDate() - day, 8, 0);
      // Today's calls never extend beyond the current browser time.
      const availableMinutes = day === 0 ? Math.max(0, Math.min(660, now.getHours() * 60 + now.getMinutes() - 480)) : 660;
      if (day === 0 && now.getHours() < 8) date.setHours(0);
      const minutes = day === 0 && now.getHours() < 8 ? now.getHours() * 60 + now.getMinutes() : availableMinutes;
      date.setMinutes(date.getMinutes() + Math.floor(random() * Math.max(1, minutes)));
      const operator = OPERATORS[Math.floor(random() * OPERATORS.length)];
      const other = OPERATORS[(OPERATORS.indexOf(operator) + 1) % OPERATORS.length];
      const roll = random(), direction = roll < 0.58 ? 'in' : roll < 0.89 ? 'out' : 'internal';
      const outcome = random(), status = outcome < 0.79 ? 'ANSWERED' : outcome < 0.92 ? 'NO ANSWER' : outcome < 0.98 ? 'BUSY' : 'FAILED';
      const external = `+7 (000) 000-${String(10 + index).padStart(2, '0')}-${String(10 + day * 10 + (index % 10)).padStart(2, '0')}`;
      const billsec = status === 'ANSWERED' ? 18 + Math.floor(random() * 510) : 0;
      const waitsec = 3 + Math.floor(random() * 29);
      const recording = status === 'ANSWERED' && random() > 0.12;
      calls.push({
        id: `demo-${day}-${String(index).padStart(3, '0')}`, timestamp: date.getTime(),
        day: localDate(date), time: date.toTimeString().slice(0, 5), direction,
        src: direction === 'in' ? external : operator.ext,
        dst: direction === 'in' ? operator.ext : direction === 'out' ? external : other.ext,
        srcName: direction === 'in' ? 'Внешний абонент' : operator.name,
        dstName: direction === 'out' ? 'Внешний абонент' : direction === 'in' ? operator.name : other.name,
        operator: operator.name, extension: operator.ext, team: operator.team,
        status, billsec, waitsec, recording, starred: false,
        comment: index % 13 === 0 ? 'Демо: уточнить детали и перезвонить' : '',
        linkedid: `demo.${day}.${index}`,
      });
    }
  }
  return calls;
}
