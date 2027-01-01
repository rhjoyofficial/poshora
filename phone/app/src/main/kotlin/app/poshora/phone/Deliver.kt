package app.poshora.phone

import android.Manifest.permission.RECEIVE_SMS
import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.ComponentName
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import java.io.IOException
import java.util.concurrent.Executors

/** Hands in what has been heard, as soon as there is internet. Without news it only shows that the phone is alive. */
class Deliver : JobService() {
    override fun onStartJob(job: JobParameters): Boolean {
        line.execute { jobFinished(job, !handIn(this)) }
        return true
    }

    /** Android has stopped it half way. The shop takes the same line twice without harm. */
    override fun onStopJob(job: JobParameters) = true

    companion object {
        private const val NOW = 1
        private const val ALIVE = 2
        private const val AT_ONCE = 50
        private const val HOURS = 4 * 3_600_000L

        /** One after the other. */
        private val line = Executors.newSingleThreadExecutor()

        fun mayRead(context: Context) = context.checkSelfPermission(RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED

        /** True when nothing is left to do. */
        fun handIn(context: Context): Boolean {
            val store = Store.of(context)
            while (true) {
                val key = store.key ?: return true
                val lines = store.waiting(AT_ONCE)
                val strange = store.strange
                val status = try {
                    Door.tell(lines, strange, mayRead(context), key)
                } catch (_: IOException) {
                    return false
                }
                when {
                    // Another shop may have been joined in the meantime.
                    store.key != key -> return false
                    status == 200 -> store.toldOf(lines, strange, System.currentTimeMillis())
                    status == 401 -> { store.leave(takenOff = true); stop(context); return true }
                    else -> return false
                }
                if (lines.size < AT_ONCE) return true
            }
        }

        fun soon(context: Context) {
            val jobs = context.getSystemService(JobScheduler::class.java)
            val fast = Build.VERSION.SDK_INT >= 31 && jobs.schedule(job(context, NOW).setExpedited(true).setPersisted(true).build()) == JobScheduler.RESULT_SUCCESS
            if (!fast) jobs.schedule(job(context, NOW).setPersisted(true).build())
        }

        fun keepAlive(context: Context) {
            val jobs = context.getSystemService(JobScheduler::class.java)
            if (jobs.getPendingJob(ALIVE) == null) jobs.schedule(job(context, ALIVE).setPeriodic(HOURS).setPersisted(true).build())
        }

        fun stop(context: Context) = context.getSystemService(JobScheduler::class.java).cancelAll()

        private fun job(context: Context, id: Int) =
            JobInfo.Builder(id, ComponentName(context, Deliver::class.java)).setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
    }
}
